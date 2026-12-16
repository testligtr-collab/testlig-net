<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Dto\ContentWorkspaceSummaryView;
use App\Dto\WorkspaceDashboardAction;
use App\Dto\WorkspaceDashboardCard;
use App\Dto\WorkspaceDashboardItem;
use App\Dto\WorkspaceDashboardView;
use App\Dto\WorkspaceFlowColumn;
use App\Entity\Assessment;
use App\Entity\ClassroomTeacherAssignment;
use App\Entity\LearningContent;
use App\Entity\Question;
use App\Entity\User;
use App\Enum\AssessmentScope;
use App\Enum\ClassroomStatus;
use App\Enum\InstitutionMembershipRole;
use App\Enum\InstitutionMembershipStatus;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentStatus;
use App\Enum\QuestionScope;
use App\Enum\TeacherAssignmentStatus;
use App\Enum\UserRole;
use App\Presentation\ContentWorkflowLabels;
use App\Repository\AssessmentRepository;
use App\Repository\QuestionRepository;
use App\Security\AdminAuthorization;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Cheap, permission-scoped counts. Teachers see only their own content totals.
 */
final class ContentWorkspaceSummary
{
    public const FLOW_LIMIT = 5;
    public const REVIEW_WAIT_HOURS = 48;

    private int $statementCount = 0;

    /** @var array<string, int> */
    private array $classroomCounts = [];

    public function __construct(
        private readonly AdminAuthorization $adminAuthorization,
        private readonly AdminLearningContentQuery $contents,
        private readonly QuestionRepository $questions,
        private readonly AssessmentRepository $assessments,
        private readonly EntityManagerInterface $entityManager,
        private readonly UrlGeneratorInterface $urls,
        private readonly ContentWorkflowLabels $labels,
        private readonly RoleHierarchyInterface $roleHierarchy,
        private readonly ClockInterface $clock,
    ) {
    }

    public function statementCount(): int
    {
        return $this->statementCount;
    }

    public function forActor(User $actor): ?ContentWorkspaceSummaryView
    {
        if (!$this->adminAuthorization->canViewLearningContentWorkspace($actor)) {
            return null;
        }

        $actorId = $actor->getId();

        return new ContentWorkspaceSummaryView(
            draftContents: $this->contents->listContents($actorId, [
                'status' => 'draft',
                'page' => 1,
                'page_size' => 1,
            ])->totalCount,
            reviewContents: $this->contents->listContents($actorId, [
                'status' => 'in_review',
                'page' => 1,
                'page_size' => 1,
            ])->totalCount,
            myQuestions: $this->questions->countCreatedBy($actor),
            myTests: $this->assessments->countCreatedBy($actor),
            ownContentCounts: $this->seesOnlyOwnContent($actor),
            canCreateContent: $this->adminAuthorization->canManageLearningContentWorkspace($actor),
            canCreateQuestion: $this->adminAuthorization->canAuthorQuestions($actor),
            canCreateTest: $this->adminAuthorization->canAuthorTests($actor),
            canOpenAdminHome: $this->adminAuthorization->canAccessAdminShell($actor),
        );
    }

    public function publishedContentCount(User $actor): int
    {
        if (!$this->adminAuthorization->canViewLearningContentWorkspace($actor)) {
            return 0;
        }

        return $this->contents->listContents($actor->getId(), [
            'status' => LearningContentStatus::Published->value,
            'page' => 1,
            'page_size' => 1,
        ])->totalCount;
    }

    public function activeClassroomCount(User $actor): int
    {
        $key = $actor->getId()->toRfc4122();
        if (isset($this->classroomCounts[$key])) {
            return $this->classroomCounts[$key];
        }

        ++$this->statementCount;
        $count = (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(assignment.id)')
            ->from(ClassroomTeacherAssignment::class, 'assignment')
            ->innerJoin('assignment.classroom', 'classroom')
            ->innerJoin('assignment.teacherMembership', 'membership')
            ->andWhere('membership.user = :actor')
            ->andWhere('membership.role = :role')
            ->andWhere('membership.status = :membershipStatus')
            ->andWhere('assignment.status = :assignmentStatus')
            ->andWhere('classroom.status = :classroomStatus')
            ->setParameter('actor', $actor->getId(), 'uuid')
            ->setParameter('role', InstitutionMembershipRole::Teacher)
            ->setParameter('membershipStatus', InstitutionMembershipStatus::Active)
            ->setParameter('assignmentStatus', TeacherAssignmentStatus::Active)
            ->setParameter('classroomStatus', ClassroomStatus::Active)
            ->getQuery()
            ->getSingleScalarResult();
        $this->classroomCounts[$key] = $count;

        return $count;
    }

    public function workspaceHome(User $actor): WorkspaceDashboardView
    {
        $this->statementCount = 0;
        $canContent = $this->adminAuthorization->canViewLearningContentWorkspace($actor);
        $canReview = $this->adminAuthorization->canReviewLearningContent($actor);
        $classrooms = $this->activeClassroomCount($actor);
        $canProduce = $canContent && (
            $this->adminAuthorization->canManageLearningContentWorkspace($actor)
            || $this->adminAuthorization->canAuthorQuestions($actor)
            || $this->adminAuthorization->canAuthorTests($actor)
        );
        $cards = [];
        $actions = [];
        $recent = [];
        $flow = [];

        if ($canContent) {
            $now = UtcInstant::ensure($this->clock->now());
            $weekStart = $now->modify('-7 days');
            $content = $this->contentCounts($actor, $weekStart);
            $questions = $this->statusCounts(Question::class, $actor, QuestionScope::Platform);
            $tests = $this->statusCounts(Assessment::class, $actor, AssessmentScope::Platform);
            $reviewCount = $canReview ? $this->reviewQueueCount() : $content['in_review'];
            $published = $canReview
                ? $this->platformPublishedCounts($weekStart)
                : ['total' => $content['published'], 'since' => $content['published_since']];
            $cards[] = new WorkspaceDashboardCard(
                'drafts',
                'Taslak içeriklerim',
                $content['draft'],
                'Sahibi olduğunuz taslaklar.',
                $this->urls->generate('app_admin_learning_contents', ['status' => 'draft']),
            );
            if ($canReview) {
                $cards[] = new WorkspaceDashboardCard(
                    'review',
                    'İnceleme kuyruğu',
                    $reviewCount,
                    'İnceleme veya iade yetkiniz olan kayıtlar.',
                    $this->urls->generate('app_admin_learning_contents', ['status' => 'in_review']),
                );
            }
            $cards[] = new WorkspaceDashboardCard(
                'published_week',
                'Bu hafta yayımlanan',
                $published['since'],
                $canReview ? 'Son 7 günde yayına alınan platform içerikleri.' : 'Son 7 günde yayına alınan içerikleriniz.',
                $this->urls->generate('app_admin_learning_contents', ['status' => 'published']),
            );
            $cards[] = new WorkspaceDashboardCard(
                'questions',
                'Sorularım',
                $questions['total'],
                \sprintf('Taslak %d, incelemede %d.', $questions['draft'], $questions['in_review']),
                $this->urls->generate('app_admin_questions'),
            );
            $cards[] = new WorkspaceDashboardCard(
                'tests',
                'Testlerim',
                $tests['total'],
                \sprintf('Taslak %d, incelemede %d. Platform kapsamı.', $tests['draft'], $tests['in_review']),
                $this->urls->generate('app_admin_tests'),
            );
            $recent = $this->recentContents($actor);
            $flow = [
                new WorkspaceFlowColumn(
                    'draft',
                    'Taslak',
                    $content['draft'],
                    $this->ownByStatus($actor, LearningContentStatus::Draft, $now),
                    $this->urls->generate('app_admin_learning_contents', ['status' => 'draft']),
                    'Sahibi olduğunuz taslaklar.',
                ),
                new WorkspaceFlowColumn(
                    'in_review',
                    'İncelemede',
                    $reviewCount,
                    $canReview ? $this->pendingReview($now) : $this->ownByStatus($actor, LearningContentStatus::InReview, $now),
                    $this->urls->generate('app_admin_learning_contents', ['status' => 'in_review']),
                    $canReview ? 'İnceleme kuyruğu.' : 'İncelemeye gönderdiğiniz içerikler.',
                ),
                new WorkspaceFlowColumn(
                    'published',
                    'Yayında',
                    $published['total'],
                    $canReview ? $this->platformPublished() : $this->ownByStatus($actor, LearningContentStatus::Published, $now),
                    $this->urls->generate('app_admin_learning_contents', ['status' => 'published']),
                    $canReview ? 'Platform içerikleri.' : 'Sahibi olduğunuz yayındaki içerikler.',
                ),
            ];
        }

        $cards[] = new WorkspaceDashboardCard(
            'classrooms',
            'Aktif sınıflarım',
            $classrooms,
            'Aktif öğretmen ataması.',
            $classrooms > 0 ? $this->urls->generate('app_teacher_classrooms') : null,
        );

        if ($this->adminAuthorization->canManageLearningContentWorkspace($actor)) {
            $actions[] = new WorkspaceDashboardAction('Yeni içerik', $this->urls->generate('app_admin_learning_content_new'));
        }
        if ($this->adminAuthorization->canAuthorQuestions($actor)) {
            $actions[] = new WorkspaceDashboardAction('Yeni soru', $this->urls->generate('app_admin_question_new'));
        }
        if ($this->adminAuthorization->canAuthorTests($actor)) {
            $actions[] = new WorkspaceDashboardAction('Yeni test', $this->urls->generate('app_admin_test_new'));
        }
        if ($classrooms > 0) {
            $actions[] = new WorkspaceDashboardAction('Sınıflarım', $this->urls->generate('app_teacher_classrooms'));
        }
        if (\in_array(UserRole::Teacher->value, $this->roleHierarchy->getReachableRoleNames($actor->getRoles()), true)) {
            $actions[] = new WorkspaceDashboardAction('Mesleki profil', $this->urls->generate('app_teacher_profile'));
        }

        return new WorkspaceDashboardView(
            intro: $this->intro($actor, $canContent, $canReview),
            cards: $cards,
            actions: $actions,
            recent: $recent,
            flow: $flow,
            showContent: $canContent,
            canReview: $canReview,
            canProduce: $canProduce,
        );
    }

    /**
     * Own learning-content totals by status plus own rows published since $since. One query.
     *
     * @return array{draft: int, in_review: int, published: int, archived: int, total: int, published_since: int}
     */
    private function contentCounts(User $actor, \DateTimeImmutable $since): array
    {
        ++$this->statementCount;
        /** @var list<array{status: mixed, total: mixed, recent: mixed}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select(
                'c.status AS status',
                'COUNT(c.id) AS total',
                'SUM(CASE WHEN c.publishedAt >= :since THEN 1 ELSE 0 END) AS recent',
            )
            ->from(LearningContent::class, 'c')
            ->andWhere('IDENTITY(c.createdBy) = :actorId')
            ->setParameter('actorId', $actor->getId(), 'uuid')
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->groupBy('c.status')
            ->getQuery()
            ->getArrayResult();
        $counts = ['draft' => 0, 'in_review' => 0, 'published' => 0, 'archived' => 0, 'total' => 0, 'published_since' => 0];
        foreach ($rows as $row) {
            $key = $this->scalarStatus($row['status']);
            $value = (int) $row['total'];
            if (\in_array($key, ['draft', 'in_review', 'published', 'archived'], true)) {
                $counts[$key] = $value;
            }
            if (LearningContentStatus::Published->value === $key) {
                $counts['published_since'] = (int) $row['recent'];
            }
            $counts['total'] += $value;
        }

        return $counts;
    }

    /**
     * Platform-scope published totals for reviewers: all, and published since $since. One query.
     *
     * @return array{total: int, since: int}
     */
    private function platformPublishedCounts(\DateTimeImmutable $since): array
    {
        ++$this->statementCount;
        /** @var array{total: mixed, recent: mixed} $row */
        $row = $this->entityManager->createQueryBuilder()
            ->select(
                'COUNT(c.id) AS total',
                'COALESCE(SUM(CASE WHEN c.publishedAt >= :since THEN 1 ELSE 0 END), 0) AS recent',
            )
            ->from(LearningContent::class, 'c')
            ->andWhere('c.status = :status')
            ->andWhere('c.scope = :scope')
            ->setParameter('status', LearningContentStatus::Published)
            ->setParameter('scope', LearningContentScope::Platform)
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getSingleResult();

        return ['total' => (int) $row['total'], 'since' => (int) $row['recent']];
    }

    /**
     * @param class-string $class
     *
     * @return array{draft: int, in_review: int, published: int, archived: int, total: int}
     */
    private function statusCounts(string $class, User $actor, AssessmentScope|QuestionScope|null $scope): array
    {
        ++$this->statementCount;
        $qb = $this->entityManager->createQueryBuilder()
            ->select('entity.status AS status', 'COUNT(entity.id) AS total')
            ->from($class, 'entity')
            ->andWhere('IDENTITY(entity.createdBy) = :actorId')
            ->setParameter('actorId', $actor->getId(), 'uuid')
            ->groupBy('entity.status');
        if (null !== $scope) {
            $qb->andWhere('entity.scope = :scope')->setParameter('scope', $scope);
        }
        /** @var list<array{status: mixed, total: mixed}> $rows */
        $rows = $qb->getQuery()->getArrayResult();
        $counts = ['draft' => 0, 'in_review' => 0, 'published' => 0, 'archived' => 0, 'total' => 0];
        foreach ($rows as $row) {
            $key = $this->scalarStatus($row['status']);
            $value = (int) $row['total'];
            if (isset($counts[$key]) && 'total' !== $key) {
                $counts[$key] = $value;
            }
            $counts['total'] += $value;
        }

        return $counts;
    }

    private function reviewQueueCount(): int
    {
        ++$this->statementCount;

        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(content.id)')
            ->from(LearningContent::class, 'content')
            ->andWhere('content.status = :status')
            ->setParameter('status', LearningContentStatus::InReview)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<WorkspaceDashboardItem>
     */
    private function recentContents(User $actor): array
    {
        ++$this->statementCount;
        /** @var list<array{title: mixed, contentType: mixed, status: mixed, updatedAt: mixed, id: mixed}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('c.title AS title', 'c.contentType AS contentType', 'c.status AS status', 'c.updatedAt AS updatedAt', 'c.id AS id')
            ->from(LearningContent::class, 'c')
            ->andWhere('IDENTITY(c.createdBy) = :actorId')
            ->setParameter('actorId', $actor->getId(), 'uuid')
            ->orderBy('c.updatedAt', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults(5)
            ->getQuery()
            ->getArrayResult();

        return $this->items($rows);
    }

    /**
     * @return list<WorkspaceDashboardItem>
     */
    /**
     * Oldest-waiting first so rows stuck in review surface at the top of the queue column.
     *
     * @return list<WorkspaceDashboardItem>
     */
    private function pendingReview(\DateTimeImmutable $now): array
    {
        ++$this->statementCount;
        /** @var list<array{title: mixed, contentType: mixed, status: mixed, updatedAt: mixed, id: mixed}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('c.title AS title', 'c.contentType AS contentType', 'c.status AS status', 'c.updatedAt AS updatedAt', 'c.id AS id')
            ->from(LearningContent::class, 'c')
            ->andWhere('c.status = :status')
            ->setParameter('status', LearningContentStatus::InReview)
            ->orderBy('c.updatedAt', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->setMaxResults(self::FLOW_LIMIT)
            ->getQuery()
            ->getArrayResult();

        return $this->items($rows, $now);
    }

    /**
     * @return list<WorkspaceDashboardItem>
     */
    private function platformPublished(): array
    {
        ++$this->statementCount;
        /** @var list<array{title: mixed, contentType: mixed, status: mixed, updatedAt: mixed, id: mixed}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('c.title AS title', 'c.contentType AS contentType', 'c.status AS status', 'c.updatedAt AS updatedAt', 'c.id AS id')
            ->from(LearningContent::class, 'c')
            ->andWhere('c.status = :status')
            ->andWhere('c.scope = :scope')
            ->setParameter('status', LearningContentStatus::Published)
            ->setParameter('scope', LearningContentScope::Platform)
            ->orderBy('c.updatedAt', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults(self::FLOW_LIMIT)
            ->getQuery()
            ->getArrayResult();

        return $this->items($rows);
    }

    /**
     * @return list<WorkspaceDashboardItem>
     */
    private function ownByStatus(User $actor, LearningContentStatus $status, \DateTimeImmutable $now): array
    {
        ++$this->statementCount;
        /** @var list<array{title: mixed, contentType: mixed, status: mixed, updatedAt: mixed, id: mixed}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('c.title AS title', 'c.contentType AS contentType', 'c.status AS status', 'c.updatedAt AS updatedAt', 'c.id AS id')
            ->from(LearningContent::class, 'c')
            ->andWhere('IDENTITY(c.createdBy) = :actorId')
            ->andWhere('c.status = :status')
            ->setParameter('actorId', $actor->getId(), 'uuid')
            ->setParameter('status', $status)
            ->orderBy('c.updatedAt', LearningContentStatus::InReview === $status ? 'ASC' : 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults(self::FLOW_LIMIT)
            ->getQuery()
            ->getArrayResult();

        return $this->items($rows, LearningContentStatus::InReview === $status ? $now : null);
    }

    /**
     * Rows idle longer than the review threshold are flagged only when $reviewNow is given.
     *
     * @param list<array{title: mixed, contentType: mixed, status: mixed, updatedAt: mixed, id: mixed}> $rows
     *
     * @return list<WorkspaceDashboardItem>
     */
    private function items(array $rows, ?\DateTimeImmutable $reviewNow = null): array
    {
        $threshold = $reviewNow?->modify(\sprintf('-%d hours', self::REVIEW_WAIT_HOURS));
        $items = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            if (!$id instanceof Uuid) {
                continue;
            }
            $title = \is_string($row['title']) ? trim($row['title']) : '';
            $updatedAt = $row['updatedAt'] instanceof \DateTimeInterface ? $row['updatedAt'] : null;
            $items[] = new WorkspaceDashboardItem(
                '' !== $title ? $title : 'Adsız içerik',
                $this->safeLabel('type', $this->scalarStatus($row['contentType'])),
                $this->safeLabel('status', $this->scalarStatus($row['status'])),
                null !== $updatedAt ? $updatedAt->format('d.m.Y H:i') : '',
                $this->urls->generate('app_admin_learning_content', ['id' => $id->toRfc4122()]),
                null !== $threshold && null !== $updatedAt && $updatedAt < $threshold,
            );
        }

        return $items;
    }

    private function safeLabel(string $kind, string $value): string
    {
        $label = $this->labels->label($kind, $value);

        return $label === $value ? 'Kayıt' : $label;
    }

    private function scalarStatus(mixed $status): string
    {
        if ($status instanceof \BackedEnum) {
            return (string) $status->value;
        }

        return \is_string($status) ? $status : '';
    }

    private function intro(User $actor, bool $canContent, bool $canReview): string
    {
        if ($this->adminAuthorization->canAccessAdminShell($actor)) {
            return 'Bu sayfa platform yetkinizin açtığı kayıtları gösterir. Yönetim kökü ayrıdır.';
        }
        if (!$canContent) {
            return 'Atandığınız aktif sınıflar.';
        }
        if ($canReview && \in_array(UserRole::Moderator->value, $actor->getRoles(), true)) {
            return 'İnceleme kuyruğu sizin kapsamdadır. Yeni kayıt oluşturma bu rolde kapalıdır.';
        }
        if ($canReview) {
            return 'İnceleme ve sahibi olduğunuz içerik.';
        }

        return 'Sahibi olduğunuz taslak içerik, soru ve testler.';
    }

    private function seesOnlyOwnContent(User $actor): bool
    {
        $roles = $actor->getRoles();
        if (!\in_array(UserRole::Teacher->value, $roles, true)) {
            return false;
        }

        return !$this->adminAuthorization->canMapCatalogCanonical($actor)
            && !\in_array(UserRole::Moderator->value, $roles, true);
    }
}
