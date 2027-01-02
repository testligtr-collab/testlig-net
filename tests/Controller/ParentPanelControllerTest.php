<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\ParentTestSummaryView;
use App\Dto\StudentProfileRequest;
use App\Entity\ParentStudentLink;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\ParentStudentLinkStatus;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\ParentStudentLinkRepository;
use App\Repository\UserRepository;
use App\Service\ParentLinkQuery;
use App\Service\ParentStudentLinkCodeManager;
use App\Service\StudentProfileManager;
use App\Service\UserAccountLifecycle;
use App\Service\UserFactory;
use App\Tests\Support\ParentStudentLinkDbCleanup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Twig\Environment;

final class ParentPanelControllerTest extends WebTestCase
{
    protected function setUp(): void
    {
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    public function testAnonymousParentRouteRedirectsToLogin(): void
    {
        $client = static::createClient();
        $client->request('GET', '/veli');
        self::assertResponseRedirects('/giris');
        $client->request('GET', '/veli/baglan');
        self::assertResponseRedirects('/giris');
    }

    public function testStaffCannotOpenParentPanel(): void
    {
        foreach ([
            UserRole::Teacher,
            UserRole::Moderator,
            UserRole::InstitutionManager,
            UserRole::Admin,
            UserRole::SuperAdmin,
        ] as $role) {
            $email = strtolower($role->name).'-panel@example.com';
            $this->createActive($email, $role);
            $client = static::createClient();
            $this->login($client, $email);
            $client->request('GET', '/veli');
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/veli/baglan');
            self::assertResponseStatusCodeSame(403);
        }
    }

    public function testParentSeesSummaryShellWithoutStudentSecrets(): void
    {
        $student = $this->createActive('secret-student@example.com', UserRole::Student, 'Ada', 'Yılmaz');
        $this->completeOnboarding($student, GradeLevel::Grade5, 'Gizli Okul', 'Gizli Şehir', 'Gizli Hedef');
        $this->createActive('secret-parent@example.com', UserRole::Parent, 'Murat', 'Demir');
        $this->link('secret-student@example.com', 'secret-parent@example.com');

        $client = static::createClient();
        $this->login($client, 'secret-parent@example.com');
        self::assertResponseRedirects('/veli');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        $cache = (string) $client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cache);
        self::assertStringContainsString('private', $cache);
        self::assertStringContainsString('noindex', (string) $client->getResponse()->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('Merhaba Murat', $html);
        self::assertStringContainsString('Ada Yılmaz', $html);
        self::assertStringContainsString('5. sınıf', $html);
        self::assertStringNotContainsString('secret-student@example.com', $html);
        self::assertStringNotContainsString('Gizli Okul', $html);
        self::assertStringNotContainsString('Gizli Şehir', $html);
        self::assertStringNotContainsString('Gizli Hedef', $html);
        self::assertStringNotContainsString('ciphertext', $html);
        self::assertStringNotContainsString('stable', $html);
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $html);
        self::assertSelectorExists('button.nav-toggle');
        self::assertSelectorExists('#parent-mobile-nav');
        self::assertSelectorExists('a[aria-current="page"]');
        foreach (['Panelim', 'Çocuklarım', 'Test sonuçları', 'Hesabım'] as $label) {
            self::assertStringContainsString($label, $html);
        }
        self::assertSelectorExists('form[action="/cikis"] input[name="_csrf_token"]');

        $client->request('GET', '/ogrenci/testler');
        self::assertResponseStatusCodeSame(403);
    }

    public function testInvalidCodeIsGenericAndCsrfIsRequired(): void
    {
        $this->createActive('csrf-parent@example.com', UserRole::Parent, 'Murat', 'Demir');
        $client = static::createClient();
        $this->login($client, 'csrf-parent@example.com');
        $client->request('POST', '/veli/baglan', ['code' => 'ABCD-EFGH-JKLM']);
        self::assertResponseStatusCodeSame(403);

        $crawler = $client->request('GET', '/veli/baglan');
        $client->submit($crawler->selectButton('Bağlantı kodunu gir')->form([
            'code' => 'LEAK-MARKER-XXXX',
            'veli_onayi' => '1',
        ]));
        self::assertResponseRedirects('/veli/baglan');
        $client->followRedirect();
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Kod geçersiz veya süresi dolmuş.', $html);
        self::assertStringNotContainsString('LEAK-MARKER-XXXX', $html);
    }

    public function testOtherChildAndRevokedLinkAreOpaque404(): void
    {
        $linked = $this->createActive('linked-student@example.com', UserRole::Student, 'Ada', 'Yılmaz');
        $this->completeOnboarding($linked, GradeLevel::Grade5, 'Gizli Okul');
        $other = $this->createActive('other-student@example.com', UserRole::Student, 'Bora', 'Kaya');
        $this->completeOnboarding($other, GradeLevel::Grade6, 'Başka Okul');
        $this->createActive('viewer-parent@example.com', UserRole::Parent, 'Murat', 'Demir');
        $this->createActive('other-parent@example.com', UserRole::Parent, 'Selin', 'Ak');
        $this->link('linked-student@example.com', 'viewer-parent@example.com');
        $this->link('other-student@example.com', 'other-parent@example.com');

        $otherRef = $this->referenceFor('other-parent@example.com', 'other-student@example.com');
        $client = static::createClient();
        $this->login($client, 'viewer-parent@example.com');
        $client->request('GET', '/veli/cocuk/'.$otherRef);
        self::assertResponseStatusCodeSame(404);

        $ownRef = $this->referenceFor('viewer-parent@example.com', 'linked-student@example.com');
        $this->endLink('linked-student@example.com', 'viewer-parent@example.com');
        $client = static::createClient();
        $this->login($client, 'viewer-parent@example.com');
        $client->request('GET', '/veli/cocuk/'.$ownRef);
        self::assertResponseStatusCodeSame(404);
    }

    public function testChildSelectorSwitchesBetweenOwnVerifiedChildrenOnly(): void
    {
        foreach ([
            ['pick-ada@example.com', 'Ada', 'Yılmaz', GradeLevel::Grade5],
            ['pick-bora@example.com', 'Bora', 'Kaya', GradeLevel::Grade6],
            ['pick-cem@example.com', 'Cem', 'Usta', GradeLevel::Grade4],
        ] as [$email, $first, $last, $grade]) {
            $student = $this->createActive($email, UserRole::Student, $first, $last);
            $this->completeOnboarding($student, $grade);
        }
        $this->createActive('pick-parent@example.com', UserRole::Parent, 'Murat', 'Demir');
        $this->createActive('pick-other@example.com', UserRole::Parent, 'Selin', 'Ak');
        $this->link('pick-ada@example.com', 'pick-parent@example.com', '203.0.113.81');
        $this->link('pick-bora@example.com', 'pick-parent@example.com', '203.0.113.81');
        $this->link('pick-cem@example.com', 'pick-other@example.com', '203.0.113.81');
        $own = $this->childReferences('pick-parent@example.com');
        $foreign = $this->childReferences('pick-other@example.com');
        $names = array_keys($own);
        sort($names);
        self::assertSame(['Ada Yılmaz', 'Bora Kaya'], $names);
        self::assertSame(['Cem Usta'], array_keys($foreign));

        $client = static::createClient();
        $this->login($client, 'pick-parent@example.com');
        $crawler = $client->request('GET', '/veli');
        self::assertResponseIsSuccessful();
        $pills = $crawler->filter('nav[aria-label="Çocuk seçimi"] a');
        self::assertCount(2, $pills);
        self::assertCount(1, $crawler->filter('nav[aria-label="Çocuk seçimi"] a[aria-current="page"]'));
        $current = trim($crawler->filter('nav[aria-label="Çocuk seçimi"] a[aria-current="page"] .pui-child-pill__name')->text());
        self::assertSame($current, trim($crawler->filter('[data-child-card] h2')->text()));
        self::assertCount(1, $crawler->filter('[data-child-card]'), 'only the selected child is expanded');

        $crawler = $client->request('GET', '/veli?cocuk='.$own['Bora Kaya']);
        self::assertResponseIsSuccessful();
        self::assertSame('Bora Kaya', trim($crawler->filter('nav[aria-label="Çocuk seçimi"] a[aria-current="page"] .pui-child-pill__name')->text()));
        self::assertSame('Bora Kaya', trim($crawler->filter('[data-child-card] h2')->text()));
        self::assertSame('/veli?cocuk='.$own['Ada Yılmaz'], $crawler->filter('nav[aria-label="Çocuk seçimi"] a:not([aria-current="page"])')->attr('href'));
        self::assertStringNotContainsString('Cem Usta', (string) $client->getResponse()->getContent());

        foreach ([$foreign['Cem Usta'], strtoupper($own['Ada Yılmaz']), 'abc', ''] as $reference) {
            $client->request('GET', '/veli?cocuk='.$reference);
            self::assertResponseStatusCodeSame(404, 'foreign or malformed child reference');
        }

        $this->endLink('pick-bora@example.com', 'pick-parent@example.com');
        $client = static::createClient();
        $this->login($client, 'pick-parent@example.com');
        $client->request('GET', '/veli?cocuk='.$own['Bora Kaya']);
        self::assertResponseStatusCodeSame(404, 'an ended link is no longer selectable');
        $crawler = $client->request('GET', '/veli');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('nav[aria-label="Çocuk seçimi"]'), 'one child needs no selector');
        self::assertSame('Ada Yılmaz', trim($crawler->filter('[data-child-card] h2')->text()));
    }

    public function testStudentCodeIsShownOnceAndOnlyOwnLinkCanBeRemoved(): void
    {
        $owner = $this->createActive('owner-student@example.com', UserRole::Student, 'Ada', 'Yılmaz');
        $this->completeOnboarding($owner, GradeLevel::Grade5, 'Gizli Okul');
        $this->createActive('owner-parent@example.com', UserRole::Parent, 'Murat', 'Demir');
        $intruder = $this->createActive('intruder-student@example.com', UserRole::Student, 'Cem', 'Usta');
        $this->completeOnboarding($intruder, GradeLevel::Grade4, 'Başka Okul');

        $client = static::createClient();
        $this->login($client, 'owner-student@example.com');
        $client->request('GET', '/ogrenci/profil/veli/kod');
        self::assertResponseStatusCodeSame(405);
        $crawler = $client->request('GET', '/ogrenci/profil');
        $client->submit($crawler->selectButton('Yeni bağlantı kodu oluştur')->form());
        self::assertResponseRedirects('/ogrenci/profil');
        $crawler = $client->followRedirect();
        $code = $crawler->filter('#parent-link-code')->attr('value');
        self::assertNotNull($code);
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('15 dakika', $html);
        self::assertStringContainsString('bir kez', $html);
        self::assertStringNotContainsString('owner-parent@example.com', $html);
        $client->request('GET', '/ogrenci/profil');
        self::assertStringNotContainsString((string) $code, (string) $client->getResponse()->getContent());

        $this->link('owner-student@example.com', 'owner-parent@example.com');
        $reference = $this->referenceFor('owner-parent@example.com', 'owner-student@example.com');
        $client = static::createClient();
        $this->login($client, 'intruder-student@example.com');
        $crawler = $client->request('GET', '/ogrenci/profil');
        $token = $crawler->filter('#parent-link-revoke-token')->attr('value');
        self::assertNotNull($token);
        $client->request('POST', '/ogrenci/profil/veli/kaldir', [
            '_token' => $token,
            'reference' => $reference,
        ]);
        self::assertResponseStatusCodeSame(404);
        self::ensureKernelShutdown();
        self::bootKernel();
        $links = static::getContainer()->get(ParentStudentLinkRepository::class);
        self::assertInstanceOf(ParentStudentLinkRepository::class, $links);
        $remaining = $links->findBy(['status' => ParentStudentLinkStatus::Verified]);
        self::assertNotEmpty($remaining);
    }

    public function testStudentAndLinkedParentSeeOnlyThatChildsGaps(): void
    {
        $student = $this->createActive('gaps-linked-student@example.com', UserRole::Student, 'Ada', 'Yılmaz');
        $this->completeOnboarding($student, GradeLevel::Grade5, 'Gizli Okul');
        $other = $this->createActive('gaps-other@example.com', UserRole::Student, 'Bora', 'Kaya');
        $this->completeOnboarding($other, GradeLevel::Grade5, 'Başka Okul');
        $this->createActive('gaps-parent@example.com', UserRole::Parent, 'Murat', 'Demir');
        $this->link('gaps-linked-student@example.com', 'gaps-parent@example.com', '203.0.113.91');
        $this->snapshot('gaps-linked-student@example.com', 'Gizli Ders', 3, 10);
        $this->snapshot('gaps-other@example.com', 'Yabanci Ders', 9, 10);

        $client = static::createClient();
        $this->login($client, 'gaps-linked-student@example.com');
        $client->request('GET', '/ogrenci/eksik-konularim');
        self::assertResponseIsSuccessful();
        $page = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Gizli Ders', $page);
        self::assertStringContainsString('Kazanımı belirsiz sorular', $page);
        self::assertStringContainsString('3/10', $page);
        self::assertStringNotContainsString('Yabanci Ders', $page);

        self::ensureKernelShutdown();
        $ref = $this->referenceFor('gaps-parent@example.com', 'gaps-linked-student@example.com');
        $parent = static::createClient();
        $this->login($parent, 'gaps-parent@example.com');
        $parent->request('GET', '/veli/cocuk/'.$ref);
        self::assertSelectorExists('[data-testid="parent-child-gaps"]');
        $parent->request('GET', '/veli/cocuk/'.$ref.'/eksik-konular');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Gizli Ders', (string) $parent->getResponse()->getContent());
        $parent->request('GET', '/veli/cocuk/'.str_repeat('a', 20).'/eksik-konular');
        self::assertResponseStatusCodeSame(404);

        self::ensureKernelShutdown();
        $staff = static::createClient();
        $this->login($staff, 'gaps-parent@example.com');
        $staff->request('GET', '/ogrenci/eksik-konularim');
        self::assertResponseStatusCodeSame(403);
    }

    public function testGapsEmptyStateWithoutResults(): void
    {
        $student = $this->createActive('gaps-empty@example.com', UserRole::Student, 'Ada', 'Yılmaz');
        $this->completeOnboarding($student, GradeLevel::Grade5, 'Okul');
        $client = static::createClient();
        $this->login($client, 'gaps-empty@example.com');
        $client->request('GET', '/ogrenci/eksik-konularim');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Henüz yeterli sonuç yok', (string) $client->getResponse()->getContent());
    }

    private function snapshot(string $email, string $subjectName, int $correct, int $total): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        $subjectId = \Symfony\Component\Uid\Uuid::v7();
        $code = 'gaps_'.bin2hex(random_bytes(3));
        $connection->executeStatement(
            "INSERT INTO subjects (id, code, name, normalized_name, slug, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
            [$subjectId->toBinary(), $code, $subjectName, mb_strtolower($subjectName), $code],
        );
        $connection->executeStatement(
            'INSERT INTO outcome_mastery_snapshots (user_id, outcome_key, subject_id, learning_outcome_id, correct_count, total_count, awarded_points, maximum_points, last_attempt_at, updated_at)
             SELECT u.id, ?, ?, NULL, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM users u WHERE u.email = ?',
            ['u'.bin2hex($subjectId->toBinary()), $subjectId->toBinary(), $correct, $total, $correct, $total, $email],
        );
        self::ensureKernelShutdown();
    }

    public function testSummaryTemplateShowsPublishedCountsOnly(): void
    {
        self::bootKernel();
        $twig = static::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $html = $twig->render('parent/_summary.html.twig', [
            'summary' => new ParentTestSummaryView(
                'Toplama',
                'Matematik',
                'Tamamlandı',
                '01.01.2026 13:00',
                true,
                '8',
                '10',
                '%80',
                4,
                1,
                2,
            ),
        ]);
        self::assertStringContainsString('Toplama', $html);
        self::assertStringContainsString('8', $html);
        self::assertStringContainsString('%80', $html);
        self::assertStringNotContainsString(' UTC', $html);
        self::assertStringContainsString('Doğru', $html);
        self::assertStringNotContainsString('çözüm', $html);
        self::assertStringNotContainsString('ciphertext', $html);
        self::assertStringNotContainsString('stable', $html);

        $progress = $twig->render('parent/_summary.html.twig', [
            'summary' => new ParentTestSummaryView(
                'Çıkarma',
                'Matematik',
                'Devam ediyor',
                '01.01.2026 14:00',
                false,
                null,
                null,
                null,
                null,
                null,
                null,
            ),
        ]);
        self::assertStringContainsString('Devam ediyor', $progress);
        self::assertStringNotContainsString('%80', $progress);
    }

    private function link(string $studentEmail, string $parentEmail, string $ip = '203.0.113.80'): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $users = static::getContainer()->get(UserRepository::class);
        $manager = static::getContainer()->get(ParentStudentLinkCodeManager::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(ParentStudentLinkCodeManager::class, $manager);
        $student = $users->findOneBy(['email' => $studentEmail]);
        $parent = $users->findOneBy(['email' => $parentEmail]);
        self::assertInstanceOf(User::class, $student);
        self::assertInstanceOf(User::class, $parent);
        $issued = $manager->issue($student);
        $manager->redeem($parent, $issued->displayCode, $ip);
        self::ensureKernelShutdown();
    }

    private function endLink(string $studentEmail, string $parentEmail): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $users = static::getContainer()->get(UserRepository::class);
        $links = static::getContainer()->get(ParentStudentLinkRepository::class);
        $manager = static::getContainer()->get(ParentStudentLinkCodeManager::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(ParentStudentLinkRepository::class, $links);
        self::assertInstanceOf(ParentStudentLinkCodeManager::class, $manager);
        $student = $users->findOneBy(['email' => $studentEmail]);
        self::assertInstanceOf(User::class, $student);
        $match = null;
        foreach ($links->findVerifiedForStudent($student->getId()) as $link) {
            if ($link->getParent()->getEmail() === $parentEmail) {
                $match = $link;
            }
        }
        self::assertInstanceOf(ParentStudentLink::class, $match);
        $manager->revokeLink($student, $match->getId());
        self::ensureKernelShutdown();
    }

    private function referenceFor(string $parentEmail, string $studentEmail): string
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $users = static::getContainer()->get(UserRepository::class);
        $query = static::getContainer()->get(ParentLinkQuery::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(ParentLinkQuery::class, $query);
        $parent = $users->findOneBy(['email' => $parentEmail]);
        self::assertInstanceOf(User::class, $parent);
        foreach ($query->childrenForParent($parent) as $child) {
            if (str_contains($studentEmail, 'other-student') && str_contains($child->displayName, 'Bora')) {
                $reference = $child->reference;
                self::ensureKernelShutdown();

                return $reference;
            }
            if (str_contains($studentEmail, 'linked-student') && str_contains($child->displayName, 'Ada')) {
                $reference = $child->reference;
                self::ensureKernelShutdown();

                return $reference;
            }
            if (str_contains($studentEmail, 'owner-student') && str_contains($child->displayName, 'Ada')) {
                $reference = $child->reference;
                self::ensureKernelShutdown();

                return $reference;
            }
        }
        self::fail('Missing child reference.');
    }

    /**
     * @return array<string, string> child display name => opaque parent panel reference
     */
    private function childReferences(string $parentEmail): array
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $users = static::getContainer()->get(UserRepository::class);
        $query = static::getContainer()->get(ParentLinkQuery::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(ParentLinkQuery::class, $query);
        $parent = $users->findOneBy(['email' => $parentEmail]);
        self::assertInstanceOf(User::class, $parent);
        $references = [];
        foreach ($query->childrenForParent($parent) as $child) {
            $references[$child->displayName] = $child->reference;
        }
        self::ensureKernelShutdown();

        return $references;
    }

    private function login(KernelBrowser $client, string $email): void
    {
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => 'Guclu-Parola-123!',
        ]));
    }

    private function createActive(string $email, UserRole $role, string $first = 'Ayşe', string $last = 'Yılmaz'): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $factory = static::getContainer()->get(UserFactory::class);
        $lifecycle = static::getContainer()->get(UserAccountLifecycle::class);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        self::assertInstanceOf(UserAccountLifecycle::class, $lifecycle);
        self::assertInstanceOf(UserRepository::class, $users);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', $first, $last, $initial);
        if (UserStatus::PendingVerification === $user->getStatus()) {
            $lifecycle->markEmailVerifiedAndActivate($user);
        }
        if ($initial !== $role) {
            $user->addGlobalRole($role);
            $users->save($user);
        }
        self::ensureKernelShutdown();

        return $user;
    }

    private function completeOnboarding(
        User $user,
        GradeLevel $grade,
        ?string $schoolName = null,
        ?string $city = null,
        ?string $learningGoal = null,
    ): void {
        self::ensureKernelShutdown();
        self::bootKernel();
        $users = static::getContainer()->get(UserRepository::class);
        $manager = static::getContainer()->get(StudentProfileManager::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(StudentProfileManager::class, $manager);
        $fresh = $users->find($user->getId());
        self::assertInstanceOf(User::class, $fresh);
        $dto = new StudentProfileRequest();
        $dto->gradeLevel = $grade;
        $dto->schoolName = $schoolName;
        $dto->city = $city;
        $dto->learningGoal = $learningGoal;
        $manager->completeOnboarding($fresh, $dto);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        \App\Tests\Support\SchoolListFixtures::assignStudentSchool($em, $fresh);
        self::ensureKernelShutdown();
    }

    private function purge(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $connection = $em->getConnection();
            ParentStudentLinkDbCleanup::deleteAll($connection);
            $schema = $connection->createSchemaManager();
            if ($schema->tablesExist(['outcome_mastery_snapshots'])) {
                $connection->executeStatement('DELETE FROM outcome_mastery_snapshots');
                $connection->executeStatement("DELETE FROM subjects WHERE code LIKE 'gaps\\_%'");
            }
            foreach (['student_profiles', 'security_audit_events', 'users'] as $table) {
                if ($schema->tablesExist([$table])) {
                    $connection->executeStatement('DELETE FROM '.$table);
                }
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
