<?php

declare(strict_types=1);

namespace App\Assessment\ManualGrading;

use App\Attempt\Answer\AttemptAnswerEncryptor;
use App\Entity\AssessmentAttempt;
use App\Entity\AssessmentAttemptAnswer;
use App\Entity\AssessmentDelivery;
use App\Entity\AssessmentItemScore;
use App\Entity\User;
use App\Enum\ScoringRunStatus;
use App\Exception\AssessmentAttemptException;
use App\Exception\AssessmentScoringException;
use App\Presentation\ResultPresentation;
use App\Question\Content\QuestionPlainText;
use App\Repository\AssessmentAttemptAnswerRepository;
use App\Service\AssessmentResultAccessGate;
use App\Service\ManualAssessmentGradingManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * M13 elle puanlama: the open-ended answers of one class assignment that wait for a teacher.
 *
 * Only items that are still manual-pending are listed, and only after
 * {@see AssessmentResultAccessGate::assertCanManuallyGrade()} passed for each attempt (the
 * teacher teaches that class, or an institution owner/manager). The written answer is decrypted
 * for exactly those items; nothing else of the attempt is opened.
 */
final class TeacherGradingQueue
{
    public const REASON = 'teacher_manual_grade';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AssessmentResultAccessGate $accessGate,
        private readonly ManualAssessmentGradingManager $grading,
        private readonly AssessmentAttemptAnswerRepository $answers,
        private readonly AttemptAnswerEncryptor $encryptor,
        private readonly ResultPresentation $presentation,
    ) {
    }

    public function pendingCount(AssessmentDelivery $delivery): int
    {
        return (int) $this->pendingQuery($delivery)
            ->select('COUNT(s.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<array{id: string, student: string, position: int, stem: list<string>, answer: string, maximum: string}>
     */
    public function pendingFor(User $actor, AssessmentDelivery $delivery): array
    {
        /** @var list<AssessmentItemScore> $scores */
        $scores = $this->pendingQuery($delivery)
            ->select('s', 'r', 'item', 'attempt', 'student')
            ->innerJoin('s.attemptItem', 'item')
            ->innerJoin('s.attempt', 'attempt')
            ->innerJoin('attempt.user', 'student')
            ->orderBy('student.lastName', 'ASC')
            ->addOrderBy('student.firstName', 'ASC')
            ->addOrderBy('item.presentationPosition', 'ASC')
            ->setMaxResults(200)
            ->getQuery()
            ->getResult();

        $allowed = [];
        $rows = [];
        foreach ($scores as $score) {
            $attempt = $score->getAttempt();
            $key = $attempt->getId()->toRfc4122();
            if (!isset($allowed[$key])) {
                $allowed[$key] = $this->mayGrade($actor, $attempt);
            }
            if (!$allowed[$key]) {
                continue;
            }
            $item = $score->getAttemptItem();
            $student = $attempt->getUser();
            $rows[] = [
                'id' => $score->getId()->toRfc4122(),
                'student' => trim($student->getFirstName().' '.$student->getLastName()),
                'position' => $item->getPresentationPosition(),
                'stem' => QuestionPlainText::lines($item->getQuestionRevision()->getStemContent()),
                'answer' => $this->writtenAnswer($attempt, $score),
                'maximum' => $this->presentation->points($score->getMaximumPoints()) ?? '0',
            ];
        }

        return $rows;
    }

    /**
     * @throws AssessmentScoringException when the item is not a pending answer of this delivery,
     *                                    the actor may not grade it or the points are invalid
     */
    public function grade(User $actor, AssessmentDelivery $delivery, string $scoreId, string $points): void
    {
        if (!Uuid::isValid($scoreId)) {
            throw AssessmentScoringException::itemNotFound();
        }
        $score = $this->entityManager->find(AssessmentItemScore::class, Uuid::fromString($scoreId));
        if (!$score instanceof AssessmentItemScore
            || !$score->getScoringRun()->getDelivery()->getId()->equals($delivery->getId())
            || ScoringRunStatus::PendingManual !== $score->getScoringRun()->getStatus()
            || !$score->isManualPending()
        ) {
            throw AssessmentScoringException::itemNotFound();
        }
        $this->grading->gradeItem(
            $score->getScoringRun(),
            $score->getAttemptItem(),
            $actor,
            str_replace(',', '.', trim($points)),
            self::REASON,
        );
    }

    private function pendingQuery(AssessmentDelivery $delivery): \Doctrine\ORM\QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->from(AssessmentItemScore::class, 's')
            ->innerJoin('s.scoringRun', 'r')
            ->where('r.delivery = :delivery')
            ->andWhere('r.status = :pending')
            ->andWhere('s.manualPending = true')
            ->setParameter('delivery', $delivery->getId(), 'uuid')
            ->setParameter('pending', ScoringRunStatus::PendingManual);
    }

    private function mayGrade(User $actor, AssessmentAttempt $attempt): bool
    {
        // The gate reloads users and memberships with read locks, which need a transaction. A plain
        // connection transaction is used so a denial does not close the EntityManager.
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->accessGate->assertCanManuallyGrade($actor, $attempt);

            return true;
        } catch (AssessmentScoringException) {
            return false;
        } finally {
            $connection->rollBack();
        }
    }

    private function writtenAnswer(AssessmentAttempt $attempt, AssessmentItemScore $score): string
    {
        $answer = $this->answers->findAnswer($attempt->getId(), $score->getAttemptItem()->getId());
        if (!$answer instanceof AssessmentAttemptAnswer) {
            return '';
        }
        try {
            $payload = $this->encryptor->decrypt(
                $answer->getAnswerCiphertext(),
                $answer->getAnswerNonce(),
                $answer->getEncryptionVersion(),
                $attempt->getId()->toRfc4122(),
                $score->getAttemptItem()->getId()->toRfc4122(),
                $attempt->getUser()->getId()->toRfc4122(),
            );
        } catch (AssessmentAttemptException) {
            return '';
        }
        $text = $payload['text'] ?? null;

        return \is_string($text) ? $text : '';
    }
}
