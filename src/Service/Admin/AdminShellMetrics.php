<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Dto\ContentWorkspaceSummaryView;
use App\Entity\Assessment;
use App\Entity\CatalogSubject;
use App\Entity\Institution;
use App\Entity\InstitutionApplication;
use App\Entity\LearningContent;
use App\Entity\NewsArticle;
use App\Entity\PaymentWebhookInboxEvent;
use App\Entity\QnaQuestion;
use App\Entity\Question;
use App\Entity\TeacherApplication;
use App\Entity\User;
use App\Enum\CatalogPublicationStatus;
use App\Enum\InstitutionStatus;
use App\Enum\LearningContentStatus;
use App\Enum\NewsArticleStatus;
use App\Enum\OnboardingApplicationStatus;
use App\Enum\PaymentWebhookInboxStatus;
use App\Enum\QnaQuestionStatus;
use App\Enum\UserStatus;
use App\FeatureFlag\FeatureFlag;
use App\PlatformSettings\PlatformSettingsProvider;
use App\Presentation\AdminIconCatalog;
use App\Security\AdminAuthorization;
use App\Turnstile\TurnstilePolicy;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Dashboard counts for surfaces the actor may already open.
 *
 * Each figure is a single COUNT. Cards link only to an existing authorized list.
 */
final class AdminShellMetrics
{
    public function __construct(
        private readonly AdminAuthorization $adminAuthorization,
        private readonly EntityManagerInterface $entityManager,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly AdminIconCatalog $icons,
        private readonly PlatformSettingsProvider $platformSettings,
        private readonly TurnstilePolicy $turnstile,
    ) {
    }

    /**
     * @return list<array{key: string, label: string, value: int, href: string|null, icon: string, tone: string}>
     */
    public function forActor(User $actor): array
    {
        if (!$this->adminAuthorization->canAccessAdminShell($actor)) {
            return [];
        }

        $cards = [];

        if ($this->adminAuthorization->canViewUsers($actor)) {
            $cards[] = $this->card('users', 'Aktif kullanıcı', $this->countStatus(User::class, UserStatus::Active), $this->urlGenerator->generate('app_admin_users'), 'users', 'users');
        }

        if ($this->adminAuthorization->canViewInstitutions($actor)) {
            $cards[] = $this->card('institutions', 'Aktif kurum', $this->countStatus(Institution::class, InstitutionStatus::Active), $this->urlGenerator->generate('app_admin_institutions'), 'institutions', 'institutions');
        }

        if ($this->adminAuthorization->canViewCatalog($actor)) {
            $cards[] = $this->card('lessons', 'Yayımlanmış ders', $this->countStatus(CatalogSubject::class, CatalogPublicationStatus::Published), $this->urlGenerator->generate('app_admin_catalog'), 'catalog', 'lessons');
        }

        if ($this->adminAuthorization->canViewLearningContentWorkspace($actor)) {
            $cards[] = $this->card('review', 'İnceleme bekleyen', $this->countStatus(LearningContent::class, LearningContentStatus::InReview), $this->urlGenerator->generate('app_admin_learning_contents'), 'learning_contents', 'review');
        }

        if ($this->adminAuthorization->canViewQuestionBank($actor)) {
            $cards[] = $this->card('questions', 'Sorular', $this->countStatus(Question::class, null), $this->urlGenerator->generate('app_admin_questions'), 'questions', 'questions');
        }

        if ($this->adminAuthorization->canViewTestBank($actor)) {
            $cards[] = $this->card('tests', 'Testler', $this->countStatus(Assessment::class, null), $this->urlGenerator->generate('app_admin_tests'), 'tests', 'tests');
        }

        return $cards;
    }

    /**
     * @param list<array{key: string, label: string, value: int, href: string|null, icon: string, tone: string}> $cards
     *
     * @return array{
     *     can_create_institution: bool,
     *     can_create_news: bool,
     *     published_contents: int,
     *     tasks: list<array{label: string, hint: string, href: string, icon: string}>,
     *     pending_todos: list<array{title: string, subtitle: string, href: string, soft: string, count: int}>,
     *     integrations: list<array{label: string, state: string, tone: string}>
     * }
     * soft is a CSS suffix (violet|teal|green|amber), not a raw color.
     * integrations keeps the Twig key for Playwright hooks; rows are "Sistem durumu".
     */
    public function overview(User $actor, ?ContentWorkspaceSummaryView $workspace, array $cards, int $publishedContents): array
    {
        $values = [];
        foreach ($cards as $card) {
            $values[$card['key']] = $card['value'];
        }

        $tasks = [];
        if (null !== $workspace && 0 === ($values['questions'] ?? -1) && $workspace->canCreateQuestion) {
            $tasks[] = [
                'label' => 'İlk soruyu oluştur',
                'hint' => 'Testlerin için soru havuzunu oluşturmaya başla.',
                'href' => $this->urlGenerator->generate('app_admin_question_new'),
                'icon' => $this->icons->resolve('questions'),
            ];
        }
        if (null !== $workspace && 0 === ($values['tests'] ?? -1) && $workspace->canCreateTest) {
            $tasks[] = [
                'label' => 'İlk testi hazırla',
                'hint' => 'Oluşturduğun sorulardan bir test hazırlamaya başla.',
                'href' => $this->urlGenerator->generate('app_admin_test_new'),
                'icon' => $this->icons->resolve('tests'),
            ];
        }
        if ($this->adminAuthorization->canViewInstitutions($actor)) {
            $tasks[] = [
                'label' => 'Kurumları yönet',
                'hint' => $this->adminAuthorization->canCreateInstitutions($actor)
                    ? 'Okul ve kurumları ekleyerek platformu büyüt.'
                    : 'Kayıtlı kurumları buradan görebilirsin.',
                'href' => $this->urlGenerator->generate('app_admin_institutions'),
                'icon' => $this->icons->resolve('institutions'),
            ];
        }

        return [
            'can_create_institution' => $this->adminAuthorization->canCreateInstitutions($actor),
            'can_create_news' => $this->adminAuthorization->canManageNews($actor),
            'published_contents' => max(0, $publishedContents),
            'tasks' => $tasks,
            'pending_todos' => $this->pendingTodos($actor, $values),
            'integrations' => $this->integrationRows(),
        ];
    }

    /**
     * @param array<string, int> $metricValues
     *
     * @return list<array{title: string, subtitle: string, href: string, soft: string, count: int}>
     */
    private function pendingTodos(User $actor, array $metricValues): array
    {
        $todos = [];

        if ($this->adminAuthorization->canManageMemberships($actor)) {
            $teacherPending = $this->countEntityStatus(TeacherApplication::class, OnboardingApplicationStatus::Pending);
            if ($teacherPending > 0) {
                $todos[] = [
                    'title' => 'Öğretmen başvuruları',
                    'subtitle' => $teacherPending.' başvuru inceleme bekliyor',
                    'href' => $this->urlGenerator->generate('app_admin_teacher_applications'),
                    'soft' => 'violet',
                    'count' => $teacherPending,
                ];
            }
            $institutionPending = $this->countEntityStatus(InstitutionApplication::class, OnboardingApplicationStatus::Pending);
            if ($institutionPending > 0) {
                $todos[] = [
                    'title' => 'Kurum başvuruları',
                    'subtitle' => $institutionPending.' başvuru inceleme bekliyor',
                    'href' => $this->urlGenerator->generate('app_admin_institution_applications'),
                    'soft' => 'teal',
                    'count' => $institutionPending,
                ];
            }
        }

        $review = $metricValues['review'] ?? 0;
        if ($review > 0 && $this->adminAuthorization->canViewLearningContentWorkspace($actor)) {
            $todos[] = [
                'title' => 'İçerik incelemesi',
                'subtitle' => $review.' içerik onay bekliyor',
                'href' => $this->urlGenerator->generate('app_admin_learning_contents'),
                'soft' => 'green',
                'count' => $review,
            ];
        }

        if ($this->adminAuthorization->canManageQnaModeration($actor)) {
            $qnaPending = $this->countQnaPending();
            if ($qnaPending > 0) {
                $todos[] = [
                    'title' => 'Soru-Cevap moderasyonu',
                    'subtitle' => $qnaPending.' soru yanıt bekliyor',
                    'href' => $this->urlGenerator->generate('app_admin_qna'),
                    'soft' => 'amber',
                    'count' => $qnaPending,
                ];
            }
        }

        return $todos;
    }

    /**
     * Real platform signals only (Depolama / webhook / Turnstile / son yayın). Unknown rows omitted.
     *
     * @return list<array{label: string, state: string, tone: string}>
     */
    private function integrationRows(): array
    {
        $snapshot = $this->platformSettings->get();
        $rows = [];

        $provider = $snapshot->uploadStorageProvider;
        if (null !== $provider && '' !== $provider) {
            $label = match ($provider) {
                'local' => 'Yerel disk',
                'bunny' => 'Bunny',
                'r2' => 'Cloudflare R2',
                default => $provider,
            };
            $rows[] = ['label' => 'Depolama', 'state' => $label, 'tone' => 'partial'];
        }

        $due = $this->countWebhookDue();
        $rows[] = [
            'label' => 'Ödeme webhook',
            'state' => 0 === $due ? 'Bekleyen yok' : $due.' bekliyor',
            'tone' => $due > 0 ? 'partial' : 'ok',
        ];

        $botOn = $snapshot->isFeatureEnabled(FeatureFlag::BotProtection);
        if ($botOn) {
            $rows[] = [
                'label' => 'Robot doğrulaması',
                'state' => $this->turnstile->keysReady() ? 'Açık' : 'Açık — anahtar eksik',
                'tone' => $this->turnstile->keysReady() ? 'ok' : 'partial',
            ];
        } else {
            $rows[] = ['label' => 'Robot doğrulaması', 'state' => 'Kapalı', 'tone' => 'planned'];
        }

        $lastPublish = $this->lastPublishedAt();
        if (null !== $lastPublish) {
            $rows[] = [
                'label' => 'Son yayın',
                'state' => $lastPublish->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('d.m.Y H:i'),
                'tone' => 'ok',
            ];
        }

        return $rows;
    }

    private function countWebhookDue(): int
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(e.id)')
            ->from(PaymentWebhookInboxEvent::class, 'e')
            ->andWhere('e.processingStatus = :received OR (e.processingStatus = :retryPending AND e.nextRetryAt <= :now)')
            ->setParameter('received', PaymentWebhookInboxStatus::Received)
            ->setParameter('retryPending', PaymentWebhookInboxStatus::RetryPending)
            ->setParameter('now', $now)
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function lastPublishedAt(): ?\DateTimeImmutable
    {
        $contentAt = $this->entityManager->createQueryBuilder()
            ->select('MAX(c.publishedAt)')
            ->from(LearningContent::class, 'c')
            ->andWhere('c.status = :status')
            ->setParameter('status', LearningContentStatus::Published)
            ->getQuery()
            ->getSingleScalarResult();
        $newsAt = $this->entityManager->createQueryBuilder()
            ->select('MAX(n.publishedAt)')
            ->from(NewsArticle::class, 'n')
            ->andWhere('n.status = :status')
            ->setParameter('status', NewsArticleStatus::Published)
            ->getQuery()
            ->getSingleScalarResult();

        $candidates = [];
        foreach ([$contentAt, $newsAt] as $raw) {
            $parsed = $this->parsePublishedAt($raw);
            if ($parsed instanceof \DateTimeImmutable) {
                $candidates[] = $parsed;
            }
        }
        if ([] === $candidates) {
            return null;
        }
        usort($candidates, static fn (\DateTimeImmutable $a, \DateTimeImmutable $b): int => $b <=> $a);

        return $candidates[0];
    }

    private function parsePublishedAt(mixed $raw): ?\DateTimeImmutable
    {
        if ($raw instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($raw);
        }
        if (!\is_string($raw) || '' === $raw) {
            return null;
        }
        try {
            return new \DateTimeImmutable($raw, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @param class-string $class
     */
    private function countStatus(string $class, ?\BackedEnum $status): int
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('COUNT(e.id)')
            ->from($class, 'e');
        if (null !== $status) {
            $qb->andWhere('e.status = :status')->setParameter('status', $status);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * @param class-string $class
     */
    private function countEntityStatus(string $class, \BackedEnum $status): int
    {
        return $this->countStatus($class, $status);
    }

    private function countQnaPending(): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(q.id)')
            ->from(QnaQuestion::class, 'q')
            ->andWhere('q.status = :status')
            ->setParameter('status', QnaQuestionStatus::Pending)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return array{key: string, label: string, value: int, href: string|null, icon: string, tone: string}
     */
    private function card(string $key, string $label, int $value, ?string $href, string $icon, string $tone): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'value' => $value,
            'href' => $href,
            'icon' => $this->icons->resolve($icon),
            'tone' => $tone,
        ];
    }
}
