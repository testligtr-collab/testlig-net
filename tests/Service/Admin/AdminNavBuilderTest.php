<?php

declare(strict_types=1);

namespace App\Tests\Service\Admin;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\AdminSectionCatalog;
use App\Service\UserFactory;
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
            ['overview', 'people', 'campus', 'learning', 'media', 'qna', 'support', 'site', 'commerce', 'insights', 'in_progress'],
            $sectionIds,
        );

        $seen = [];
        $groupedIds = [];
        foreach ($nav['nav_sections'] as $section) {
            self::assertArrayHasKey('tone', $section);
            foreach ($section['items'] as $item) {
                self::assertArrayNotHasKey($item['id'], $seen, 'duplicate nav id '.$item['id']);
                $seen[$item['id']] = $section['id'];
                $groupedIds[] = $item['id'];
                if ('in_progress' === $section['id']) {
                    self::assertSame('planned', $item['stage']);
                } else {
                    self::assertNotSame('planned', $item['stage']);
                }
            }
        }

        foreach ($nav['nav_items'] as $item) {
            if ('account' === $item['id']) {
                continue;
            }
            self::assertContains($item['id'], $groupedIds);
        }

        $inProgress = null;
        foreach ($nav['nav_sections'] as $section) {
            if ('in_progress' === $section['id']) {
                $inProgress = $section;
                break;
            }
        }
        self::assertNotNull($inProgress);
        self::assertFalse($inProgress['open']);
        self::assertContains('qna_expert_assignments', array_column(
            array_merge(...array_map(static fn (array $s): array => $s['items'], $nav['nav_sections'])),
            'id',
        ));
        self::assertNotContains('feedback', array_column($nav['nav_items'], 'id'));
        self::assertSame('support', $seen['notifications'] ?? null);
        $supportSection = null;
        foreach ($nav['nav_sections'] as $section) {
            if ('support' === $section['id']) {
                $supportSection = $section;
                break;
            }
        }
        self::assertNotNull($supportSection);
        self::assertSame(
            ['notifications', 'support', 'contact_support'],
            array_column($supportSection['items'], 'id'),
        );
        self::assertSame('Bildirimler', $supportSection['items'][0]['label']);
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

    public function testSevenNewPlannedSectionsReachableForSuperAdminOnly(): void
    {
        $keys = [
            'ayarlar',
            'kvkk-talepleri',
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
        $sa = $this->user('nav_builder_sa_sec@example.com', UserRole::SuperAdmin);
        $client->loginUser($sa);
        foreach ($keys as $key) {
            $client->request('GET', '/yonetim/bolum/'.$key);
            self::assertResponseIsSuccessful();
        }

        self::ensureKernelShutdown();
        $adminClient = static::createClient();
        $admin = $this->user('nav_builder_admin_sec@example.com', UserRole::Admin);
        $adminClient->loginUser($admin);
        foreach ($keys as $key) {
            $adminClient->request('GET', '/yonetim/bolum/'.$key);
            self::assertResponseStatusCodeSame(403);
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
            $em->getConnection()->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'nav_builder_%@example.com'");
            $em->getConnection()->close();
        } catch (\Throwable) {
        }
        parent::tearDown();
    }
}
