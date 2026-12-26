<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\StudentProfileRequest;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\CatalogTopicRepository;
use App\Repository\UserRepository;
use App\Service\CatalogImport\CatalogImportService;
use App\Service\CatalogPublish\CatalogPublishTreeService;
use App\Service\StudentProfileManager;
use App\Service\UserFactory;
use App\Tests\Support\AccessEntitlementDbCleanup;
use App\Tests\Support\LearningContentDbCleanup;
use App\Tests\Support\QuestionBankDbCleanup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class VideoLibraryCatalogTest extends WebTestCase
{
    private const FIXTURE = 'data/catalog/meb/tymm-2026/grade-1-matematik.yaml';
    private const TOPIC_PATH = '/ogrenci/dersler/matematik/nesnelerin-geometrisi-1/uzamsal-iliskiler';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    public function testAdminCatalogPublishWatchAndGradeIsolation(): void
    {
        $this->importAndPublishTymm();
        $topicId = $this->topicId('uzamsal-iliskiler');

        $sa = $this->createUser('video_lib_sa@example.com', UserRole::SuperAdmin);
        $admin = $this->createUser('video_lib_admin@example.com', UserRole::Admin);
        $teacher = $this->createUser('video_lib_teacher@example.com', UserRole::Teacher);
        $student = $this->createUser('video_lib_student@example.com', UserRole::Student);
        $this->completeOnboarding($student, GradeLevel::Grade1);
        $other = $this->createUser('video_lib_other@example.com', UserRole::Student);
        $this->completeOnboarding($other, GradeLevel::Grade5);

        foreach ([$admin, $teacher, $student] as $denied) {
            $client = $this->browser();
            $this->login($client, $denied->getEmail());
            $client->request('GET', '/yonetim/bolum/video-katalog');
            self::assertResponseStatusCodeSame(403);
        }

        $anon = $this->browser();
        $anon->request('GET', '/yonetim/bolum/video-katalog');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', self::TOPIC_PATH);
        self::assertResponseRedirects('/giris');

        $saClient = $this->browser();
        $this->login($saClient, $sa->getEmail());
        $page = $saClient->request('GET', '/yonetim/bolum/video-katalog');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Video kataloğu');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/bolum/video-katalog"]');

        $saClient->request('POST', '/yonetim/bolum/video-katalog', [
            '_token' => $this->token($page, 'admin_video_library_create'),
            'title' => 'Uzamsal anlatım',
            'description' => 'Kısa katalog videosu',
            'url' => '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>',
            'topic_id' => $topicId,
        ]);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="video-library-error"]', 'YouTube veya Vimeo');

        $page = $saClient->request('GET', '/yonetim/bolum/video-katalog');
        $saClient->request('POST', '/yonetim/bolum/video-katalog', [
            '_token' => $this->token($page, 'admin_video_library_create'),
            'title' => 'Uzamsal anlatım',
            'description' => 'Kısa katalog videosu',
            'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'topic_id' => $topicId,
        ]);
        self::assertResponseRedirects('/yonetim/bolum/video-katalog');
        $page = $saClient->followRedirect();
        self::assertSelectorTextContains('[data-testid="video-library-list"]', 'Uzamsal anlatım');
        self::assertSelectorTextContains('[data-testid="video-library-list"]', 'Taslak');
        self::assertStringNotContainsString('dQw4w9WgXcQ', $saClient->getResponse()->getContent() ?: '');

        $studentClient = $this->browser();
        $this->login($studentClient, $student->getEmail());
        $studentClient->request('GET', self::TOPIC_PATH);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="topic-catalog-videos"]');
        self::assertStringNotContainsString('Uzamsal anlatım', $studentClient->getResponse()->getContent() ?: '');

        $saClient->submit($page->filter('[data-testid="video-library-publish"]')->form());
        self::assertTrue($saClient->getResponse()->isRedirect('/yonetim/bolum/video-katalog'));

        $studentClient = $this->browser();
        $this->login($studentClient, $student->getEmail());
        $topic = $studentClient->request('GET', self::TOPIC_PATH);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorExists('[data-testid="topic-catalog-videos"]');
        self::assertSelectorTextContains('[data-testid="topic-catalog-videos"]', 'Uzamsal anlatım');
        self::assertSelectorTextContains('[data-testid="video-progress"]', '0 / 1 video izlendi');
        $html = $studentClient->getResponse()->getContent() ?: '';
        self::assertStringContainsString('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', $html);
        self::assertStringNotContainsString('www.youtube.com/watch', $html);
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $html);

        $watch = $topic->filter('[data-testid="video-watch"]')->form();
        $studentClient->submit($watch);
        self::assertResponseRedirects(self::TOPIC_PATH);
        $studentClient->followRedirect();
        self::assertSelectorTextContains('[data-testid="video-progress"]', '1 / 1 video izlendi');
        self::assertSelectorExists('[data-testid="video-watched"]');

        $library = $studentClient->request('GET', '/ogrenci/kutuphane?tur=video');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="library-list"]', 'Uzamsal anlatım');
        self::assertSame(self::TOPIC_PATH.'#konu-videolari', $library->filter('[data-type="video"] a.pui-btn--outline')->attr('href'));

        $otherClient = $this->browser();
        $this->login($otherClient, $other->getEmail());
        $otherClient->request('GET', self::TOPIC_PATH);
        self::assertResponseStatusCodeSame(404);
        $otherClient->request('GET', '/ogrenci/kutuphane');
        self::assertSelectorExists('[data-testid="library-empty"]');

        $teacherClient = $this->browser();
        $this->login($teacherClient, $teacher->getEmail());
        $teacherClient->request('POST', self::TOPIC_PATH.'/video-izledim', [
            '_token' => 'x',
            'watch_key' => 'aaaaaaaaaaaaaaaaaaaa',
        ]);
        self::assertResponseStatusCodeSame(403);
    }

    private function importAndPublishTymm(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var CatalogImportService $import */
        $import = static::getContainer()->get(CatalogImportService::class);
        /** @var CatalogPublishTreeService $publisher */
        $publisher = static::getContainer()->get(CatalogPublishTreeService::class);
        $path = \dirname(__DIR__, 2).\DIRECTORY_SEPARATOR.str_replace('/', \DIRECTORY_SEPARATOR, self::FIXTURE);
        $import->import($path, apply: true, updateExisting: false);
        $publisher->publish('TYMM-2026', 'MAT', 1, 7, 19, apply: true);
        self::ensureKernelShutdown();
    }

    private function topicId(string $slug): string
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var CatalogTopicRepository $topics */
        $topics = static::getContainer()->get(CatalogTopicRepository::class);
        foreach ($topics->findBindablePublished() as $topic) {
            if ($slug === $topic->getSlug()) {
                $id = $topic->getId()->toRfc4122();
                self::ensureKernelShutdown();

                return $id;
            }
        }
        self::fail('Published topic missing: '.$slug);
    }

    private function token(\Symfony\Component\DomCrawler\Crawler $crawler, string $id): string
    {
        unset($id);
        $token = $crawler->filter('input[name="_token"]')->first()->attr('value');
        self::assertIsString($token);

        return $token;
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    private function login(KernelBrowser $client, string $email): void
    {
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => 'Guclu-Parola-123!',
        ]));
        $client->followRedirect();
    }

    private function createUser(string $email, UserRole $role): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var UserFactory $factory */
        $factory = static::getContainer()->get(UserFactory::class);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ad', 'Yonetici', $initial);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        /** @var UserRepository $users */
        $users = static::getContainer()->get(UserRepository::class);
        $users->save($user);
        self::ensureKernelShutdown();

        return $user;
    }

    private function completeOnboarding(User $user, GradeLevel $grade): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var UserRepository $users */
        $users = static::getContainer()->get(UserRepository::class);
        $fresh = $users->find($user->getId());
        self::assertInstanceOf(User::class, $fresh);
        /** @var StudentProfileManager $manager */
        $manager = static::getContainer()->get(StudentProfileManager::class);
        $dto = new StudentProfileRequest();
        $dto->gradeLevel = $grade;
        $manager->completeOnboarding($fresh, $dto);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        \App\Tests\Support\SchoolListFixtures::assignStudentSchool($em, $fresh);
        self::ensureKernelShutdown();
    }

    private function cleanup(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $conn = $em->getConnection();
            $schema = $conn->createSchemaManager();
            foreach (['student_video_watches', 'video_library_items'] as $table) {
                if ($schema->tablesExist([$table])) {
                    $conn->executeStatement('DELETE FROM '.$table);
                }
            }
            if ($schema->tablesExist(['catalog_topic_lessons'])) {
                $conn->executeStatement('DELETE FROM catalog_topic_lessons');
            }
            AccessEntitlementDbCleanup::deleteAll($conn);
            LearningContentDbCleanup::deleteLearningContents($conn);
            foreach (['catalog_topics', 'catalog_units', 'catalog_subjects'] as $table) {
                if ($schema->tablesExist([$table])) {
                    $conn->executeStatement('DELETE FROM '.$table);
                }
            }
            QuestionBankDbCleanup::deleteTables($conn, [
                'curriculum_learning_outcomes',
                'curriculum_topics',
                'curriculum_units',
                'curriculum_programs',
                'subjects',
            ]);
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action LIKE 'video_library_%'");
            }
            foreach (['student_profiles', 'users'] as $table) {
                if ($schema->tablesExist([$table])) {
                    $conn->executeStatement('DELETE FROM '.$table);
                }
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
