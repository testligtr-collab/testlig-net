<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\Assessment;
use App\Entity\LearningContent;
use App\Entity\Question;
use App\Entity\User;
use App\Enum\AssessmentScope;
use App\Enum\AssessmentStatus;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentStatus;
use App\Enum\LearningContentType;
use App\Enum\QuestionScope;
use App\Enum\QuestionStatus;
use App\Question\Content\QuestionPlainText;
use App\Repository\QuestionRevisionRepository;
use App\Security\AssessmentPermission;
use App\Security\LearningContentPermission;
use App\Security\QuestionPermission;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * M07 editör paneli: platform questions, tests and learning contents waiting in review, oldest
 * first, in one list. Each row is shown only if the actor's existing voter allows reviewing or
 * publishing it; approving still happens on the item's own page with its own checks.
 */
final class AdminReviewQueue
{
    public const PER_KIND_LIMIT = 100;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly QuestionRevisionRepository $questionRevisions,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public const KINDS = ['question', 'test', 'content', 'game', 'simulation'];

    /**
     * @return array{rows: list<array{key: string, kind: string, kind_label: string, title: string, meta: string, author: string, own: bool, waiting_since: \DateTimeImmutable, waiting_days: int, href: string}>, counts: array{question: int, test: int, content: int, game: int, simulation: int}}
     */
    public function forActor(User $actor, ?string $kind, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $rows = [];
        $counts = ['question' => 0, 'test' => 0, 'content' => 0, 'game' => 0, 'simulation' => 0];

        foreach ($this->inReview(Question::class, 'scope', QuestionScope::Platform, QuestionStatus::InReview) as $question) {
            \assert($question instanceof Question);
            if (!$this->security->isGranted(QuestionPermission::REVIEW, $question)) {
                continue;
            }
            ++$counts['question'];
            $revision = $this->questionRevisions->findForQuestionNumber($question, $question->getCurrentRevisionNumber());
            $stem = null === $revision ? '' : implode(' ', QuestionPlainText::lines($revision->getStemContent()));
            $rows[] = $this->row('question', 'Soru', $question->getId()->toRfc4122(), $question->getCode().('' !== $stem ? ' — '.mb_substr($stem, 0, 90) : ''), $this->meta($question->getSubject()->getName(), $question->getGradeLevel()->value, $question->getCode()), $question->getCreatedBy(), $actor, $question->getUpdatedAt(), $now, $this->urls->generate('app_admin_question_show', ['id' => $question->getId()->toRfc4122()]));
        }
        foreach ($this->inReview(Assessment::class, 'scope', AssessmentScope::Platform, AssessmentStatus::InReview) as $assessment) {
            \assert($assessment instanceof Assessment);
            if (!$this->security->isGranted(AssessmentPermission::REVIEW, $assessment)) {
                continue;
            }
            ++$counts['test'];
            $title = $assessment->getCurrentRevision()?->getTitle() ?? $assessment->getCode();
            $rows[] = $this->row('test', 'Test', $assessment->getId()->toRfc4122(), $title, $this->meta($assessment->getSubject()?->getName(), $assessment->getGradeLevel()->value, $assessment->getCode()), $assessment->getCreatedBy(), $actor, $assessment->getUpdatedAt(), $now, $this->urls->generate('app_admin_test_show', ['id' => $assessment->getId()->toRfc4122()]));
        }
        foreach ($this->inReview(LearningContent::class, 'scope', LearningContentScope::Platform, LearningContentStatus::InReview) as $content) {
            \assert($content instanceof LearningContent);
            if (!$this->security->isGranted(LearningContentPermission::PUBLISH, $content)) {
                continue;
            }
            [$contentKind, $contentLabel] = match ($content->getContentType()) {
                LearningContentType::EducationalGame => ['game', 'Oyun'],
                LearningContentType::Simulation => ['simulation', 'Simülasyon'],
                default => ['content', 'İçerik'],
            };
            ++$counts[$contentKind];
            $rows[] = $this->row($contentKind, $contentLabel, $content->getId()->toRfc4122(), $content->getTitle(), $this->meta($content->getSubject()->getName(), $content->getGradeLevel()->value, $content->getCode()), $content->getCreatedBy(), $actor, $content->getUpdatedAt(), $now, $this->urls->generate('app_admin_learning_content', ['id' => $content->getId()->toRfc4122()]));
        }

        if (null !== $kind) {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['kind'] === $kind));
        }
        usort($rows, static fn (array $a, array $b): int => $a['waiting_since'] <=> $b['waiting_since']);

        return ['rows' => $rows, 'counts' => $counts];
    }

    /**
     * @param class-string $class
     *
     * @return list<object>
     */
    private function inReview(string $class, string $scopeField, \BackedEnum $scope, \BackedEnum $status): array
    {
        /** @var list<object> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from($class, 'e')
            ->andWhere('e.'.$scopeField.' = :scope')
            ->andWhere('e.status = :status')
            ->setParameter('scope', $scope)
            ->setParameter('status', $status)
            ->orderBy('e.updatedAt', 'ASC')
            ->setMaxResults(self::PER_KIND_LIMIT)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    private function meta(?string $subject, int $grade, string $code): string
    {
        return implode(' · ', array_filter([$subject, $grade.'. sınıf', $code], static fn (?string $part): bool => null !== $part && '' !== $part));
    }

    /**
     * @return array{key: string, kind: string, kind_label: string, title: string, meta: string, author: string, own: bool, waiting_since: \DateTimeImmutable, waiting_days: int, href: string}
     */
    private function row(string $kind, string $label, string $id, string $title, string $meta, User $author, User $actor, \DateTimeImmutable $since, \DateTimeImmutable $now, string $href): array
    {
        $days = $since < $now ? (int) $since->diff($now)->days : 0;

        return [
            'key' => $kind.'-'.$id,
            'kind' => $kind,
            'kind_label' => $label,
            'title' => $title,
            'meta' => $meta,
            'author' => trim($author->getFirstName().' '.$author->getLastName()),
            'own' => $author->getId()->equals($actor->getId()),
            'waiting_since' => $since,
            'waiting_days' => $days,
            'href' => $href,
        ];
    }
}
