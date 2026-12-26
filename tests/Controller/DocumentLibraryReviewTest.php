<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\CatalogTopic;
use App\Entity\Subject;
use App\Enum\GradeLevel;
use App\Enum\UserRole;
use App\Repository\DocumentLibraryItemRepository;
use App\Service\CatalogWriteService;
use App\Service\DocumentLibraryManager;
use App\Service\SubjectManager;
use App\Tests\Support\HomeworkTestFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class DocumentLibraryReviewTest extends WebTestCase
{
    use HomeworkTestFixtures;

    private const PASSWORD = 'Guclu-Parola-123!';

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        putenv('HOMEWORK_PDF_UPLOAD_ENABLED=0');
        putenv('HOMEWORK_PDF_SCAN_READY=0');
        $_ENV['HOMEWORK_PDF_UPLOAD_ENABLED'] = '0';
        $_SERVER['HOMEWORK_PDF_UPLOAD_ENABLED'] = '0';
        $_ENV['HOMEWORK_PDF_SCAN_READY'] = '0';
        $_SERVER['HOMEWORK_PDF_SCAN_READY'] = '0';
        self::bootKernel();
        $this->rebindDeliveryFixtures();
        $this->cleanupLibrary();
        $this->cleanupHomework();
    }

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();
        putenv('HOMEWORK_PDF_UPLOAD_ENABLED=0');
        putenv('HOMEWORK_PDF_SCAN_READY=0');
        $_ENV['HOMEWORK_PDF_UPLOAD_ENABLED'] = '0';
        $_SERVER['HOMEWORK_PDF_UPLOAD_ENABLED'] = '0';
        $_ENV['HOMEWORK_PDF_SCAN_READY'] = '0';
        $_SERVER['HOMEWORK_PDF_SCAN_READY'] = '0';
        self::bootKernel();
        $this->rebindDeliveryFixtures();
        $this->cleanupLibrary();
        $this->cleanupHomework();
        parent::tearDown();
    }

    public function testTeacherUploadReviewPublishAndStudentLibraryStayIsolated(): void
    {
        $ctx = $this->homeworkContext('m19a');
        $other = $this->homeworkContext('m19b');
        $students = $this->enrollStudents($ctx, 1);
        $foreignStudents = $this->enrollStudents($other, 1);
        $catalog = $this->seedCatalog($ctx['sa'], 'm19a', GradeLevel::Grade9);
        $admin = $this->activeUser('m19a-admin@example.com', UserRole::Teacher);
        $admin->addGlobalRole(UserRole::Admin);
        $users = static::getContainer()->get(\App\Repository\UserRepository::class);
        self::assertInstanceOf(\App\Repository\UserRepository::class, $users);
        $users->save($admin);

        $teacher = $this->clientFor($ctx['teacher']->getEmail());
        $crawler = $teacher->request('GET', '/ogretmen/dokumanlar');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="document-upload-closed"]');
        self::assertSame(0, $crawler->filter('input[name="pdf"]')->count());

        $teacher->request('POST', '/ogretmen/dokumanlar', [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            'baslik' => 'Kapali deneme',
            'ders' => $catalog['subject_id'],
            'sinif' => '9',
            'konu' => $catalog['topic_id'],
        ], ['pdf' => $this->pdfUpload('Kapali.pdf')]);
        self::assertResponseRedirects('/ogretmen/dokumanlar');
        self::assertSame(0, $this->itemCount());

        $this->openGate();
        $teacher = $this->clientFor($ctx['teacher']->getEmail());
        $crawler = $teacher->request('GET', '/ogretmen/dokumanlar');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="document-upload-closed"]');
        $teacher->request('POST', '/ogretmen/dokumanlar', [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            'baslik' => 'Kesirler föyü',
            'ders' => $catalog['subject_id'],
            'sinif' => '9',
            'konu' => $catalog['topic_id'],
        ], ['pdf' => $this->pdfUpload('Kesirler.pdf')]);
        self::assertResponseRedirects('/ogretmen/dokumanlar');
        $teacher->followRedirect();
        self::assertSelectorExists('[data-testid="teacher-documents-list"]');
        self::assertStringContainsString('Kesirler föyü', (string) $teacher->getResponse()->getContent());
        self::assertStringNotContainsString('storage', strtolower((string) $teacher->getResponse()->getContent()));

        $reference = $this->onlyReference();
        $student = $this->clientFor($students[0]->getUser()->getEmail());
        $student->request('GET', '/ogrenci/kutuphane');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Kesirler föyü', (string) $student->getResponse()->getContent());
        $student->request('GET', '/ogrenci/kutuphane/dokuman/'.$reference);
        self::assertResponseStatusCodeSame(404);

        $teacher->request('POST', '/yonetim/bolum/dokuman-kuyrugu/'.$reference.'/yayin', [
            '_token' => 'x',
        ]);
        self::assertTrue(\in_array($teacher->getResponse()->getStatusCode(), [403, 404], true));

        $adminClient = $this->clientFor($admin->getEmail());
        $queue = $adminClient->request('GET', '/yonetim/bolum/dokuman-kuyrugu');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="admin-document-queue"]');
        self::assertStringContainsString('Kesirler föyü', (string) $adminClient->getResponse()->getContent());
        $publishToken = $queue->filter('form[action$="/yayin"] input[name="_token"]')->count();
        self::assertSame(0, $publishToken);
        $adminClient->request('POST', '/yonetim/bolum/dokuman-kuyrugu/'.$reference.'/pdf-onay', [
            '_token' => $queue->filter('form[action$="/pdf-onay"] input[name="_token"]')->attr('value'),
        ]);
        self::assertResponseRedirects('/yonetim/bolum/dokuman-kuyrugu');
        $queue = $adminClient->followRedirect();
        $adminClient->request('POST', '/yonetim/bolum/dokuman-kuyrugu/'.$reference.'/yayin', [
            '_token' => $queue->filter('form[action$="/yayin"] input[name="_token"]')->attr('value'),
        ]);
        self::assertResponseRedirects('/yonetim/bolum/dokuman-kuyrugu');

        $student = $this->clientFor($students[0]->getUser()->getEmail());
        $library = $student->request('GET', '/ogrenci/kutuphane?tur=dokuman');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Kesirler föyü', (string) $student->getResponse()->getContent());
        $open = $library->filter('[data-testid="library-list"] .library-item a.pui-btn')->attr('href');
        self::assertSame('/ogrenci/kutuphane/dokuman/'.$reference, $open);
        $student->request('GET', $open);
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $student->getResponse()->headers->get('Content-Type'));
        self::assertInstanceOf(BinaryFileResponse::class, $student->getResponse());

        $foreign = $this->clientFor($foreignStudents[0]->getUser()->getEmail());
        $foreign->request('GET', '/ogrenci/kutuphane');
        self::assertStringNotContainsString('Kesirler föyü', (string) $foreign->getResponse()->getContent());
        $foreign->request('GET', '/ogrenci/kutuphane/dokuman/'.$reference);
        self::assertResponseStatusCodeSame(404);

        $otherTeacher = $this->clientFor($other['teacher']->getEmail());
        $otherTeacher->request('GET', '/ogretmen/dokumanlar/'.$reference.'/pdf');
        self::assertResponseStatusCodeSame(404);

        $teacher = $this->clientFor($ctx['teacher']->getEmail());
        $teacher->request('GET', '/ogretmen/dokumanlar?sinif=5');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="teacher-documents-empty"]');
    }

    public function testStudentAndAnonymousCannotOpenTeacherLibrary(): void
    {
        $ctx = $this->homeworkContext('m19c');
        $students = $this->enrollStudents($ctx, 1);
        self::ensureKernelShutdown();
        $anon = static::createClient();
        $anon->request('GET', '/ogretmen/dokumanlar');
        self::assertResponseRedirects();

        $student = $this->clientFor($students[0]->getUser()->getEmail());
        $student->request('GET', '/ogretmen/dokumanlar');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return array{subject_id: string, topic_id: string}
     */
    private function seedCatalog(\App\Entity\User $sa, string $prefix, GradeLevel $grade): array
    {
        $subjects = static::getContainer()->get(SubjectManager::class);
        $catalog = static::getContainer()->get(CatalogWriteService::class);
        self::assertInstanceOf(SubjectManager::class, $subjects);
        self::assertInstanceOf(CatalogWriteService::class, $catalog);
        $subject = $subjects->create($sa, $prefix.'_subj', 'Subject '.$prefix, 'create_s');
        self::assertInstanceOf(Subject::class, $subject);
        $catalogSubject = $catalog->createSubject($grade, 'Matematik '.$prefix, null, 1);
        $catalog->assignCanonicalSubject($sa, $catalogSubject->getId(), $subject->getId());
        $unit = $catalog->createUnit($catalogSubject->getId(), 'Tema '.$prefix, null, 0);
        $topic = $catalog->createTopic($unit->getId(), 'Konu '.$prefix, 'Özet', 0, 15);
        $catalog->publishSubject($catalogSubject->getId());
        $catalog->publishUnit($unit->getId());
        $catalog->publishTopic($topic->getId());
        self::assertInstanceOf(CatalogTopic::class, $topic);

        return [
            'subject_id' => $subject->getId()->toRfc4122(),
            'topic_id' => $topic->getId()->toRfc4122(),
        ];
    }

    private function openGate(): void
    {
        self::ensureKernelShutdown();
        putenv('HOMEWORK_PDF_UPLOAD_ENABLED=1');
        putenv('HOMEWORK_PDF_SCAN_READY=1');
        $_ENV['HOMEWORK_PDF_UPLOAD_ENABLED'] = '1';
        $_SERVER['HOMEWORK_PDF_UPLOAD_ENABLED'] = '1';
        $_ENV['HOMEWORK_PDF_SCAN_READY'] = '1';
        $_SERVER['HOMEWORK_PDF_SCAN_READY'] = '1';
        self::bootKernel();
        $this->rebindDeliveryFixtures();
    }

    private function clientFor(string $email): KernelBrowser
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => self::PASSWORD,
        ]));
        $client->followRedirect();

        return $client;
    }

    private function pdfUpload(string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'pdf');
        self::assertNotFalse($path);
        file_put_contents($path, "%PDF-1.4\n".$name."\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");

        return new UploadedFile($path, $name, 'application/pdf', \UPLOAD_ERR_OK, true);
    }

    private function itemCount(): int
    {
        $repo = static::getContainer()->get(DocumentLibraryItemRepository::class);
        self::assertInstanceOf(DocumentLibraryItemRepository::class, $repo);

        return \count($repo->findForAdmin(null));
    }

    private function onlyReference(): string
    {
        $repo = static::getContainer()->get(DocumentLibraryItemRepository::class);
        $library = static::getContainer()->get(DocumentLibraryManager::class);
        self::assertInstanceOf(DocumentLibraryItemRepository::class, $repo);
        self::assertInstanceOf(DocumentLibraryManager::class, $library);
        $items = $repo->findForAdmin(null);
        self::assertCount(1, $items);

        return $library->reference($items[0]);
    }

    private function cleanupLibrary(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        $schema = $connection->createSchemaManager();
        if ($schema->tablesExist(['document_library_items'])) {
            $connection->executeStatement('DELETE FROM document_library_items');
        }
        if ($schema->tablesExist(['learning_document_assets'])) {
            $connection->executeStatement('DELETE FROM learning_document_assets');
        }
        foreach (['catalog_topics', 'catalog_units', 'catalog_subjects'] as $table) {
            if ($schema->tablesExist([$table])) {
                $connection->executeStatement('DELETE FROM '.$table);
            }
        }
    }
}
