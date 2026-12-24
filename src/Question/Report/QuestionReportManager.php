<?php

declare(strict_types=1);

namespace App\Question\Report;

use App\Dto\SecurityAuditContext;
use App\Entity\AssessmentAttempt;
use App\Entity\Institution;
use App\Entity\Question;
use App\Entity\QuestionReport;
use App\Entity\User;
use App\Enum\QuestionReportReason;
use App\Enum\QuestionReportStatus;
use App\Enum\QuestionScope;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Repository\AssessmentAttemptItemRepository;
use App\Repository\QuestionReportRepository;
use App\Service\SecurityAuditRecorder;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Students report a question from their own finished test; the question's owner closes it.
 */
final class QuestionReportManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AssessmentAttemptItemRepository $items,
        private readonly QuestionReportRepository $reports,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param AssessmentAttempt $attempt a finished attempt the caller already proved belongs to $student
     */
    public function report(User $student, AssessmentAttempt $attempt, int $position, string $reason, string $note): void
    {
        if (!$attempt->getUser()->getId()->equals($student->getId())) {
            throw QuestionReportException::because('Bu soruyu bildiremezsin.');
        }
        $reasonCase = QuestionReportReason::tryFrom($reason);
        if (null === $reasonCase) {
            throw QuestionReportException::because('Bir bildirim nedeni seç.');
        }
        $note = trim((string) preg_replace('/\s+/u', ' ', $note));
        if (mb_strlen($note) > QuestionReport::NOTE_MAX) {
            throw QuestionReportException::because('Not en fazla '.QuestionReport::NOTE_MAX.' karakter olabilir.');
        }
        if (1 === preg_match('/[<>]/', $note)) {
            throw QuestionReportException::because('Not < veya > karakteri içeremez.');
        }
        $item = null;
        foreach ($this->items->findItemsForAttemptOrdered($attempt->getId()) as $candidate) {
            if ($candidate->getPresentationPosition() === $position) {
                $item = $candidate;
                break;
            }
        }
        if (null === $item) {
            throw QuestionReportException::because('Soru bulunamadı.');
        }
        $revision = $item->getQuestionRevision();
        $question = $revision->getQuestion();
        if ($this->reports->existsFor($question, $student)) {
            throw QuestionReportException::because('Bu soruyu zaten bildirdin. Teşekkürler!');
        }

        $report = QuestionReport::open($revision, $student, $reasonCase, '' === $note ? null : $note, $this->clock->now());
        $this->entityManager->persist($report);
        $this->auditRecorder->record(new SecurityAuditContext(
            action: SecurityAuditAction::QuestionReported,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $student,
            metadata: [
                'source' => 'question_report',
                'question_id' => $question->getId()->toRfc4122(),
                'institution_id' => $question->getInstitution()?->getId()->toRfc4122(),
                'reason' => $reasonCase->value,
            ],
            captureRequestHashes: false,
        ), false);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw QuestionReportException::because('Bu soruyu zaten bildirdin. Teşekkürler!');
        }
    }

    /**
     * Closes every open report on the question. $institution null means the platform team.
     */
    public function closeAll(User $actor, Question $question, ?Institution $institution, QuestionReportStatus $status): int
    {
        if (null === $institution) {
            if (QuestionScope::Platform !== $question->getScope()) {
                throw QuestionReportException::because('Bu soru platform sorusu değil.');
            }
        } elseif (QuestionScope::Institution !== $question->getScope()
            || !$question->getInstitution()?->getId()->equals($institution->getId())) {
            throw QuestionReportException::because('Bu soru bu kuruma ait değil.');
        }
        $open = $this->reports->openForQuestion($question);
        if ([] === $open) {
            return 0;
        }
        $now = $this->clock->now();
        foreach ($open as $report) {
            $report->close($status, $actor, $now);
        }
        $this->auditRecorder->record(new SecurityAuditContext(
            action: SecurityAuditAction::QuestionReportClosed,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'source' => 'question_report',
                'question_id' => $question->getId()->toRfc4122(),
                'institution_id' => $institution?->getId()->toRfc4122(),
                'new_status' => $status->value,
                'closed_reports' => \count($open),
            ],
            captureRequestHashes: false,
        ), false);
        $this->entityManager->flush();

        return \count($open);
    }
}
