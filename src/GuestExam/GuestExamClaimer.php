<?php

declare(strict_types=1);

namespace App\GuestExam;

use App\Entity\GuestExamRun;
use App\Entity\User;
use App\Exception\StudentPracticeException;
use App\Service\StudentAssessmentPractice;
use App\Service\StudentProfileManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Moves a finished guest run into the signed-in student's account (once). Runs from the student
 * dashboard, so the student is verified and has picked a grade. Never throws; the outcome is a
 * short message for the dashboard or null when there was nothing to move.
 */
final class GuestExamClaimer
{
    public function __construct(
        private readonly GuestExam $guestExam,
        private readonly StudentAssessmentPractice $practice,
        private readonly StudentProfileManager $profiles,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{type: 'success'|'info', message: string}|null
     */
    public function claim(User $student, ?string $token): ?array
    {
        $run = $this->guestExam->runFor($token);
        // A run started with a teacher's exam code belongs to that class assignment, not to practice.
        if (!$run instanceof GuestExamRun || !$run->isFinished() || null !== $run->getClaimResult() || null !== $run->getAccessCode()) {
            return null;
        }
        $profile = $this->profiles->findForUser($student);
        if (null === $profile || !$profile->isOnboardingCompleted()) {
            return null;
        }
        $assessment = $run->getAssessment();
        if ($assessment->getGradeLevel() !== $profile->getGradeLevel()) {
            $this->mark($run, $student, GuestExamRun::CLAIM_SKIPPED);

            return ['type' => 'info', 'message' => 'Misafir olarak çözdüğün deneme başka bir sınıfa ait olduğu için hesabına eklenemedi.'];
        }
        try {
            $imported = $this->practice->importGuestAnswers($student, $profile->getGradeLevel(), $assessment->getCode(), $run->getAnswers());
        } catch (StudentPracticeException|\App\Exception\AssessmentAttemptException|\App\Exception\AssessmentScoringException $exception) {
            $this->logger->warning('guest exam claim failed', ['run' => $run->getId()->toRfc4122(), 'error' => $exception::class]);
            $this->mark($run, $student, GuestExamRun::CLAIM_SKIPPED);

            return ['type' => 'info', 'message' => 'Misafir olarak çözdüğün deneme hesabına eklenemedi.'];
        }
        $this->mark($run, $student, $imported ? GuestExamRun::CLAIM_IMPORTED : GuestExamRun::CLAIM_SKIPPED);

        return $imported
            ? ['type' => 'success', 'message' => 'Misafir olarak çözdüğün "'.$run->getRevision()->getTitle().'" denemesi hesabına eklendi. Sonuçlarında doğru cevapları ve çözümleri görebilirsin.']
            : ['type' => 'info', 'message' => 'Bu denemeyi hesabında zaten çözmüşsün; misafir sonucun ayrıca eklenmedi.'];
    }

    private function mark(GuestExamRun $run, User $student, string $result): void
    {
        $run->markClaimed($student, $result, $this->clock->now());
        $this->entityManager->flush();
    }
}
