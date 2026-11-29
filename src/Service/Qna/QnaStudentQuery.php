<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Dto\QnaStudentQuestionDetail;
use App\Dto\QnaStudentQuestionSummary;
use App\Entity\QnaAnswer;
use App\Entity\QnaQuestion;
use App\Entity\User;
use App\Enum\QnaQuestionStatus;
use App\Repository\QnaAnswerRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Ownership-scoped read queries for student Q&A list and detail views.
 */
final class QnaStudentQuery
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly QnaAnswerRepository $answers,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * @return list<QnaStudentQuestionSummary>
     */
    public function listForStudent(User $student): array
    {
        /** @var list<QnaQuestion> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('q', 'cs', 'cu', 'ct')
            ->from(QnaQuestion::class, 'q')
            ->innerJoin('q.catalogSubject', 'cs')
            ->innerJoin('q.catalogUnit', 'cu')
            ->innerJoin('q.catalogTopic', 'ct')
            ->andWhere('IDENTITY(q.student) = :studentId')
            ->setParameter('studentId', $student->getId(), 'uuid')
            ->orderBy('q.createdAt', 'DESC')
            ->addOrderBy('q.id', 'DESC')
            ->getQuery()
            ->getResult();

        $summaries = [];
        foreach ($rows as $row) {
            $status = $row->getStatus();
            $summaries[] = new QnaStudentQuestionSummary(
                $row->getId()->toRfc4122(),
                $row->getCatalogSubject()->getName(),
                $row->getCatalogUnit()->getName(),
                $row->getCatalogTopic()->getName(),
                \sprintf(
                    '%s · %s · %s',
                    $row->getCatalogSubject()->getName(),
                    $row->getCatalogUnit()->getName(),
                    $row->getCatalogTopic()->getName(),
                ),
                $status->tone(),
                $status->label(),
                QnaText::excerpt($row->getQuestionText()),
                QnaText::formatIstanbul($row->getCreatedAt()),
                QnaQuestionStatus::Answered === $status ? 'Yanıtı gör' : 'Detayı gör',
            );
        }

        return $summaries;
    }

    public function detailForStudent(User $student, Uuid $questionId): ?QnaStudentQuestionDetail
    {
        /** @var QnaQuestion|null $question */
        $question = $this->entityManager->createQueryBuilder()
            ->select('q', 'cs', 'cu', 'ct')
            ->from(QnaQuestion::class, 'q')
            ->innerJoin('q.catalogSubject', 'cs')
            ->innerJoin('q.catalogUnit', 'cu')
            ->innerJoin('q.catalogTopic', 'ct')
            ->andWhere('q.id = :id')
            ->andWhere('IDENTITY(q.student) = :studentId')
            ->setParameter('id', $questionId, 'uuid')
            ->setParameter('studentId', $student->getId(), 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if (!$question instanceof QnaQuestion) {
            return null;
        }

        $answer = $this->answers->findOneByQuestion($question);
        $status = $question->getStatus();
        $subject = $question->getCatalogSubject();
        $unit = $question->getCatalogUnit();
        $topic = $question->getCatalogTopic();

        return new QnaStudentQuestionDetail(
            $question->getId()->toRfc4122(),
            $question->getGradeLevel()->value,
            $subject->getName(),
            $unit->getName(),
            $topic->getName(),
            $this->urls->generate('app_student_course_topic', [
                'subjectSlug' => $subject->getSlug(),
                'unitSlug' => $unit->getSlug(),
                'topicSlug' => $topic->getSlug(),
            ]),
            $status->tone(),
            $status->label(),
            QnaQuestionStatus::Answered === $status && $answer instanceof QnaAnswer,
            $question->getQuestionText(),
            QnaText::formatIstanbul($question->getCreatedAt()),
            $answer?->getAnswerText(),
            $answer instanceof QnaAnswer ? QnaText::formatIstanbul($answer->getCreatedAt()) : null,
        );
    }
}
