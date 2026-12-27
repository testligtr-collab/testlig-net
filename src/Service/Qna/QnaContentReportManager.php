<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Dto\SecurityAuditContext;
use App\Entity\QnaAnswer;
use App\Entity\QnaContentReport;
use App\Entity\QnaPublicPublication;
use App\Entity\QnaQuestion;
use App\Entity\User;
use App\Enum\QnaContentReportReason;
use App\Enum\QnaContentReportStatus;
use App\Enum\QnaContentReportTarget;
use App\Enum\QnaPublicPublicationStatus;
use App\Enum\QnaQuestionScope;
use App\Enum\QnaQuestionStatus;
use App\Enum\QnaQuestionVisibility;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\UserRole;
use App\Exception\QnaException;
use App\Repository\QnaAnswerRepository;
use App\Repository\QnaContentReportRepository;
use App\Repository\QnaPublicPublicationRepository;
use App\Repository\QnaQuestionRepository;
use App\Security\AdminAuthorization;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\FreshUserLoader;
use App\Service\SecurityAuditRecorder;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Uid\Uuid;

/**
 * Authenticated Q&A complaints and SuperAdmin queue closure.
 *
 * Students report an expert answer on their own visible question.
 * Experts report a visible question in their assigned scope.
 * Signed-in visitors report a published showcase item by slug.
 * Closing a report never hides the question; hide remains a separate SuperAdmin action.
 */
final class QnaContentReportManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FreshUserLoader $freshUsers,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly QnaQuestionRepository $questions,
        private readonly QnaAnswerRepository $answers,
        private readonly QnaContentReportRepository $reports,
        private readonly QnaPublicPublicationRepository $publications,
        private readonly QnaExpertScopeResolverInterface $scopeResolver,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.qna_content_report')]
        private readonly RateLimiterFactory $reportLimiter,
    ) {
    }

    public function reportStudentAnswer(User $actor, Uuid $questionId, string $reason, string $note): QnaContentReport
    {
        $fresh = $this->requireActiveUser($actor);
        if (!\in_array(UserRole::Student->value, $fresh->getRoles(), true)) {
            throw QnaException::unauthorized();
        }

        $question = $this->questions->findFreshById($questionId);
        if (!$question instanceof QnaQuestion || !$question->getStudent()->getId()->equals($fresh->getId())) {
            throw QnaException::notFound();
        }
        if (!$question->isVisible() || QnaQuestionStatus::Answered !== $question->getStatus()) {
            throw QnaException::notFound();
        }
        $answer = $this->answers->findOneByQuestion($question);
        if (!$answer instanceof QnaAnswer) {
            throw QnaException::notFound();
        }

        return $this->openReport($fresh, $question, $answer, QnaContentReportTarget::Answer, $reason, $note);
    }

    public function reportExpertQuestion(User $actor, Uuid $questionId, string $reason, string $note): QnaContentReport
    {
        $fresh = $this->requireActiveUser($actor);
        if (!$this->adminAuthorization->canAccessExpertQnaQueue($fresh)) {
            throw QnaException::unauthorized();
        }

        $question = $this->questions->findFreshById($questionId);
        if (!$question instanceof QnaQuestion || !$this->scopeResolver->canAccessQuestion($fresh, $question) || !$question->isVisible()) {
            throw QnaException::notFound();
        }

        return $this->openReport($fresh, $question, null, QnaContentReportTarget::Question, $reason, $note);
    }

    public function reportPublishedShowcase(User $actor, string $slug, string $reason, string $note): QnaContentReport
    {
        $fresh = $this->requireActiveUser($actor);
        $publication = $this->findPublishableBySlug($slug);
        if (!$publication instanceof QnaPublicPublication) {
            throw QnaException::publicationNotFound();
        }

        $question = $publication->getQuestion();
        $answer = $this->answers->findOneByQuestion($question);

        return $this->openReport(
            $fresh,
            $question,
            $answer instanceof QnaAnswer ? $answer : null,
            QnaContentReportTarget::Question,
            $reason,
            $note,
        );
    }

    public function close(User $actor, Uuid $reportId, string $outcome): QnaContentReport
    {
        $fresh = $this->requireActiveUser($actor);
        if (!$this->adminAuthorization->canManageQnaModeration($fresh)) {
            throw QnaException::unauthorized();
        }

        $status = match ($outcome) {
            'resolved' => QnaContentReportStatus::Resolved,
            'dismissed' => QnaContentReportStatus::Dismissed,
            default => throw QnaException::invalidReport('Kapatma sonucu geçersiz.'),
        };

        $report = $this->reports->findFreshById($reportId);
        if (!$report instanceof QnaContentReport) {
            throw QnaException::reportNotFound();
        }
        if (QnaContentReportStatus::Open !== $report->getStatus()) {
            throw QnaException::conflict();
        }

        $report->close($status, $fresh, $this->clock->now());
        $this->entityManager->flush();

        $reportIdStr = $report->getId()->toRfc4122();
        $questionIdStr = $report->getQuestion()->getId()->toRfc4122();
        $this->auditRecorder->record(new SecurityAuditContext(
            action: SecurityAuditAction::QnaContentReportClosed,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $fresh,
            metadata: [
                'resource_type' => 'qna_content_report',
                'resource_id' => $reportIdStr,
                'qna_content_report_id' => $reportIdStr,
                'qna_question_id' => $questionIdStr,
                'qna_report_target' => $report->getTarget()->value,
                'status' => $report->getStatus()->value,
            ],
            correlationId: Uuid::v7()->toRfc4122(),
        ));

        return $report;
    }

    public function alreadyReported(User $actor, QnaQuestion $question, QnaContentReportTarget $target): bool
    {
        return $this->reports->existsFor($actor, $question, $target);
    }

    public function findQuestionForStudent(User $student, Uuid $questionId): ?QnaQuestion
    {
        $question = $this->questions->findFreshById($questionId);
        if (!$question instanceof QnaQuestion || !$question->getStudent()->getId()->equals($student->getId())) {
            return null;
        }

        return $question;
    }

    private function openReport(
        User $reporter,
        QnaQuestion $question,
        ?QnaAnswer $answer,
        QnaContentReportTarget $target,
        string $rawReason,
        string $rawNote,
    ): QnaContentReport {
        $reason = QnaContentReportReason::tryFrom($rawReason);
        if (!$reason instanceof QnaContentReportReason) {
            throw QnaException::invalidReport('Bir bildirim nedeni seç.');
        }

        $note = trim((string) preg_replace('/\s+/u', ' ', $rawNote));
        if (mb_strlen($note) > QnaContentReport::NOTE_MAX) {
            throw QnaException::invalidReport('Not en fazla '.QnaContentReport::NOTE_MAX.' karakter olabilir.');
        }
        if (1 === preg_match('/[<>]/', $note)) {
            throw QnaException::invalidReport('Not < veya > karakteri içeremez.');
        }

        $limit = $this->reportLimiter->create($reporter->getId()->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            throw QnaException::rateLimited();
        }

        if ($this->reports->existsFor($reporter, $question, $target)) {
            throw QnaException::alreadyReported();
        }

        $report = QnaContentReport::open(
            $question,
            $answer,
            $reporter,
            $target,
            $reason,
            '' === $note ? null : $note,
            $this->clock->now(),
        );

        try {
            $this->entityManager->persist($report);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw QnaException::alreadyReported();
        }

        $reportIdStr = $report->getId()->toRfc4122();
        $questionIdStr = $question->getId()->toRfc4122();
        $metadata = [
            'resource_type' => 'qna_content_report',
            'resource_id' => $reportIdStr,
            'qna_content_report_id' => $reportIdStr,
            'qna_question_id' => $questionIdStr,
            'qna_report_target' => $target->value,
            'status' => $report->getStatus()->value,
        ];
        if ($answer instanceof QnaAnswer) {
            $metadata['qna_answer_id'] = $answer->getId()->toRfc4122();
        }

        $this->auditRecorder->record(new SecurityAuditContext(
            action: SecurityAuditAction::QnaContentReported,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $reporter,
            metadata: $metadata,
            correlationId: Uuid::v7()->toRfc4122(),
        ));

        return $report;
    }

    private function requireActiveUser(User $actor): User
    {
        $fresh = $this->freshUsers->findFreshLockedUser($actor->getId(), LockMode::NONE);
        if (!$fresh instanceof User || !$this->activeUsers->isActiveAndVerified($fresh)) {
            throw QnaException::unauthorized();
        }

        return $fresh;
    }

    private function findPublishableBySlug(string $slug): ?QnaPublicPublication
    {
        $normalized = mb_strtolower(trim($slug), 'UTF-8');
        if ('' === $normalized) {
            return null;
        }

        $publication = $this->publications->findOneBySlug($normalized);
        if (!$publication instanceof QnaPublicPublication) {
            return null;
        }
        $question = $publication->getQuestion();
        if (QnaPublicPublicationStatus::Published !== $publication->getStatus()
            || QnaQuestionVisibility::Visible !== $question->getVisibility()
            || QnaQuestionStatus::Answered !== $question->getStatus()
            || QnaQuestionScope::Platform !== $question->getScope()
        ) {
            return null;
        }

        return $publication;
    }
}
