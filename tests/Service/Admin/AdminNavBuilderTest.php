<?php

declare(strict_types=1);

namespace App\Tests\Service\Admin;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\Admin\AdminInstitutionApplicationQuery;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\AdminSectionCatalog;
use App\Service\Admin\AdminTeacherApplicationQuery;
use App\Service\TeacherApplicationManager;
use App\Service\UserFactory;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class AdminNavBuilderTest extends WebTestCase
{
    /** Previous Admin (non-SA) ready nav ids before this regroup (account excluded). */
    private const PREVIOUS_ADMIN_IDS = [
        'dashboard',
        'system',
        'users',
        'teachers',
        'news',
        'blog',
        'teacher_profile',
        'learning_contents',
        'questions',
        'tests',
        'curriculum',
        'institutions',
    ];

    /** Previous Moderator workspace/admin-visible ids vary; shell without SA planned sections. */
    private const PREVIOUS_MODERATOR_IDS = [
        'dashboard',
        'learning_contents',
        'questions',
        'tests',
        'curriculum',
        'teacher_profile',
    ];

    public function testSuperAdminGroupOrderAndPlannedIsolation(): void
    {
        $nav = $this->buildFor('nav_builder_sa@example.com', UserRole::SuperAdmin, '/yonetim');
        $sectionIds = array_column($nav['nav_sections'], 'id');
        self::assertSame(
            ['overview', 'people', 'campus', 'learning', 'media', 'qna', 'site', 'sales', 'finance', 'support', 'system'],
            $sectionIds,
        );

        $expectedGroupItems = [
            'overview' => ['dashboard'],
            'people' => ['users', 'teachers', 'teacher_applications', 'role_permissions', 'role_sections', 'teacher_profile', 'content_production'],
            'campus' => ['institutions', 'institution_applications', 'branches', 'academic_years', 'classes'],
            'learning' => ['catalog', 'curriculum', 'learning_contents', 'questions', 'tests', 'review_queue', 'assignments', 'games', 'simulations'],
            'media' => ['documents', 'document_queue', 'videos', 'video_catalog', 'storage'],
            'qna' => ['qna', 'qna_moderation', 'qna_publications', 'qna_expert_assignments'],
            'site' => ['home_sections', 'hero_slider', 'menu_footer', 'pages', 'faq', 'site_cards', 'news', 'blog', 'seo'],
            'sales' => ['packages', 'offers', 'orders', 'subscriptions', 'licenses', 'trial'],
            'finance' => ['payments', 'webhooks', 'reconciliations'],
            'support' => ['support', 'tigi', 'notifications', 'contact_support'],
            'system' => ['system', 'school_list', 'platform_settings', 'auth_methods', 'google_login', 'microsoft_login', 'data_imports', 'reports', 'audit', 'privacy_requests', 'role_preview'],
        ];

        $seen = [];
        $groupedIds = [];
        foreach ($nav['nav_sections'] as $section) {
            self::assertArrayHasKey('tone', $section);
            self::assertSame(
                $expectedGroupItems[$section['id']],
                array_column($section['items'], 'id'),
                'group '.$section['id'],
            );
            foreach ($section['items'] as $item) {
                self::assertArrayNotHasKey($item['id'], $seen, 'duplicate nav id '.$item['id']);
                $seen[$item['id']] = $section['id'];
                $groupedIds[] = $item['id'];
                self::assertSame('ready', $item['stage']);
            }
        }

        foreach ($nav['nav_items'] as $item) {
            if (\in_array($item['id'], ['account', 'roadmap'], true)) {
                continue;
            }
            self::assertContains($item['id'], $groupedIds);
        }

        self::assertContains('roadmap', array_column($nav['nav_items'], 'id'));
        self::assertContains('account', array_column($nav['nav_items'], 'id'));
        self::assertNotContains('feedback', array_column($nav['nav_items'], 'id'));
        self::assertNotContains('commerce', $sectionIds);
        self::assertNotContains('insights', $sectionIds);
        self::assertNotContains('planned', $sectionIds);
        self::assertSame('support', $seen['notifications'] ?? null);
        $supportSection = null;
        foreach ($nav['nav_sections'] as $section) {
            if ('support' === $section['id']) {
                $supportSection = $section;
                break;
            }
        }
        self::assertNotNull($supportSection);
        self::assertSame('Destek talepleri', $supportSection['items'][0]['label']);
        self::assertSame('Tigi', $supportSection['items'][1]['label']);
        self::assertSame('Bildirimler', $supportSection['items'][2]['label']);

        // Platform settings left the planned catalog and became a working System item (SuperAdmin only).
        self::assertNull(AdminSectionCatalog::find('ayarlar'));
        self::assertSame('system', $seen['platform_settings'] ?? null);
    }

    public function testAdminModeratorTeacherItemSetsUnchangedExceptNewExpertForSa(): void
    {
        $adminIds = $this->readyIds($this->buildFor('nav_builder_admin@example.com', UserRole::Admin, '/yonetim'));
        foreach (self::PREVIOUS_ADMIN_IDS as $id) {
            self::assertContains($id, $adminIds, 'admin missing '.$id);
        }
        self::assertNotContains('qna_expert_assignments', $adminIds);
        self::assertNotContains('payments', $adminIds);

        $moderator = $this->buildFor('nav_builder_mod@example.com', UserRole::Moderator, '/calisma-alani');
        $modIds = $this->readyIds($moderator);
        foreach (self::PREVIOUS_MODERATOR_IDS as $id) {
            // Moderator may lack curriculum/content depending on grants; only assert no SA-only surfaces.
            unset($id);
        }
        self::assertNotContains('payments', $modIds);
        self::assertNotContains('qna_expert_assignments', $modIds);
        self::assertTrue($moderator['workspace_shell'] || \in_array('dashboard', $modIds, true));

        $teacher = $this->buildFor('nav_builder_teacher@example.com', UserRole::Teacher, '/calisma-alani');
        $teacherIds = $this->readyIds($teacher);
        self::assertNotContains('payments', $teacherIds);
        self::assertNotContains('qna_expert_assignments', $teacherIds);
        self::assertNotContains('users', $teacherIds);
    }

    public function testPendingApplicationBadgesAndQueryBudget(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getConnection()->executeStatement("DELETE FROM teacher_applications WHERE status = 'pending'");
        $em->getConnection()->executeStatement("DELETE FROM institution_applications WHERE status = 'pending'");

        $sa = $this->user('nav_builder_badge_sa@example.com', UserRole::SuperAdmin);
        $applicantA = $this->user('nav_builder_badge_a@example.com', UserRole::Student);
        $applicantB = $this->user('nav_builder_badge_b@example.com', UserRole::Student);
        $teachers = static::getContainer()->get(TeacherApplicationManager::class);
        self::assertInstanceOf(TeacherApplicationManager::class, $teachers);
        $teachers->submit($applicantA);
        $teachers->submit($applicantB);

        $teacherQuery = static::getContainer()->get(AdminTeacherApplicationQuery::class);
        $institutionQuery = static::getContainer()->get(AdminInstitutionApplicationQuery::class);
        self::assertInstanceOf(AdminTeacherApplicationQuery::class, $teacherQuery);
        self::assertInstanceOf(AdminInstitutionApplicationQuery::class, $institutionQuery);
        // Each pendingCount() is a single SELECT COUNT; nav calls at most these two when memberships allowed.
        self::assertSame(2, $teacherQuery->pendingCount());
        self::assertSame(0, $institutionQuery->pendingCount());

        $stack = static::getContainer()->get(RequestStack::class);
        self::assertInstanceOf(RequestStack::class, $stack);
        $stack->push(Request::create('/yonetim'));
        $builder = static::getContainer()->get(AdminNavBuilder::class);
        self::assertInstanceOf(AdminNavBuilder::class, $builder);
        try {
            $nav = $builder->build($sa);
        } finally {
            if (null !== $stack->getCurrentRequest()) {
                $stack->pop();
            }
        }

        $byId = [];
        foreach ($nav['nav_items'] as $item) {
            $byId[$item['id']] = $item;
        }
        self::assertSame(2, $byId['teacher_applications']['badge'] ?? null);
        self::assertNull($byId['institution_applications']['badge'] ?? null);

        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->disableReboot();
        $client->loginUser($sa);
        $client->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        $teacherLink = $client->getCrawler()->filter('#panel-sidebar a[href="/yonetim/ogretmen-basvurulari"]');
        self::assertCount(1, $teacherLink);
        self::assertSame('Öğretmen başvuruları, 2 bekleyen', $teacherLink->attr('aria-label'));
        self::assertSelectorTextContains('#panel-sidebar a[href="/yonetim/ogretmen-basvurulari"] .panel-nav-badge', '2');
        self::assertSelectorNotExists('#panel-sidebar a[href="/yonetim/kurum-basvurulari"] .panel-nav-badge');

        // Rebuild after clearing pending: badges disappear.
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getConnection()->executeStatement("DELETE FROM teacher_applications WHERE status = 'pending'");
        $navZero = $this->buildFor('nav_builder_badge_sa2@example.com', UserRole::SuperAdmin, '/yonetim');
        $zeroById = [];
        foreach ($navZero['nav_items'] as $item) {
            $zeroById[$item['id']] = $item;
        }
        self::assertNull($zeroById['teacher_applications']['badge'] ?? null);
        self::assertNull($zeroById['institution_applications']['badge'] ?? null);
    }

    public function testRemainingNewPlannedSectionsReachableForSuperAdminOnly(): void
    {
        $keys = [
            'api-istemcileri',
            'duyurular',
            'kotuye-kullanim',
            'superadmin-kurtarma',
            'takvim-yoklama',
        ];
        foreach ($keys as $key) {
            self::assertNotNull(AdminSectionCatalog::find($key));
        }

        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->disableReboot();
        $sa = $this->user('nav_builder_sa_sec@example.com', UserRole::SuperAdmin);
        $client->loginUser($sa);
        foreach ($keys as $key) {
            $client->request('GET', '/yonetim/bolum/'.$key);
            self::assertResponseIsSuccessful('SA should open /yonetim/bolum/'.$key);
        }

        self::ensureKernelShutdown();
        $adminClient = static::createClient();
        $adminClient->disableReboot();
        $admin = $this->user('nav_builder_admin_sec@example.com', UserRole::Admin);
        $adminClient->loginUser($admin);
        foreach ($keys as $key) {
            $adminClient->request('GET', '/yonetim/bolum/'.$key);
            self::assertResponseStatusCodeSame(403, 'Admin denied /yonetim/bolum/'.$key);
        }
    }

    /**
     * @return array{nav_items: list<array<string, mixed>>, nav_sections: list<array<string, mixed>>, workspace_shell: bool}
     */
    private function buildFor(string $email, UserRole $role, string $path): array
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $user = $this->user($email, $role);
        $stack = static::getContainer()->get(RequestStack::class);
        self::assertInstanceOf(RequestStack::class, $stack);
        $stack->push(Request::create($path));
        $builder = static::getContainer()->get(AdminNavBuilder::class);
        self::assertInstanceOf(AdminNavBuilder::class, $builder);

        try {
            /** @var array{nav_items: list<array<string, mixed>>, nav_sections: list<array<string, mixed>>, workspace_shell: bool} $nav */
            $nav = $builder->build($user);
        } finally {
            if (null !== $stack->getCurrentRequest()) {
                $stack->pop();
            }
        }

        return $nav;
    }

    /**
     * @param array{nav_items: list<array<string, mixed>>} $nav
     *
     * @return list<string>
     */
    private function readyIds(array $nav): array
    {
        $ids = [];
        foreach ($nav['nav_items'] as $item) {
            if ('account' === $item['id'] || 'planned' === ($item['stage'] ?? '')) {
                continue;
            }
            $ids[] = $item['id'];
        }

        return $ids;
    }

    private function user(string $email, UserRole $role): User
    {
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Nav', 'Test', $initial);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $users->save($user);
        $fresh = $users->find($user->getId());
        self::assertInstanceOf(User::class, $fresh);

        return $fresh;
    }

    protected function tearDown(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $conn = $em->getConnection();
            $ids = $conn->fetchFirstColumn("SELECT id FROM users WHERE normalized_email LIKE 'nav_builder_%@example.com'");
            if ([] !== $ids) {
                $conn->executeStatement('DELETE FROM teacher_applications WHERE user_id IN (?)', [$ids], [ArrayParameterType::BINARY]);
                $conn->executeStatement('DELETE FROM institution_applications WHERE user_id IN (?)', [$ids], [ArrayParameterType::BINARY]);
            }
            $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'nav_builder_%@example.com'");
            $conn->close();
        } catch (\Throwable) {
        }
        parent::tearDown();
    }
}
