<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\CurriculumProgram;
use App\Entity\User;
use App\Enum\CurriculumStatus;
use App\Enum\GradeLevel;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\CurriculumProgramRepository;
use App\Repository\SubjectRepository;
use App\Repository\UserRepository;
use App\Service\CurriculumImport\OfficialTymmImportService;
use App\Service\CurriculumImport\OfficialTymmProgramDocument;
use App\Service\CurriculumImport\OfficialTymmProgramYamlLoader;
use App\Service\CurriculumProgramManager;
use App\Service\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Yaml\Yaml;

final class AdminCurriculumTymmViewHttpTest extends WebTestCase
{
    private const PASSWORD = 'Guclu-Parola-123!';

    public function testImportedDraftShowsOfficialThemeOutcomesAndHidesThemFromSelectorsUntilPublish(): void
    {
        $client = static::createClient();
        $suffix = bin2hex(random_bytes(3));
        $adminEmail = 'g86c-sa-'.$suffix.'@example.com';
        $this->persistUser($adminEmail, UserRole::SuperAdmin);
        $this->ensureSuperAdmin();

        [$turkce, $fen] = $this->importCopies($suffix);
        $turkceProgram = $this->programFor($turkce);
        $fenProgram = $this->programFor($fen);
        self::assertSame(CurriculumStatus::Draft, $turkceProgram->getStatus());

        $this->authenticate($client, $adminEmail);
        $client->request('GET', '/yonetim/programlar?q='.$turkce->programCode);
        self::assertResponseIsSuccessful();
        $list = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Kaynak: TYMM-2026 (otomatik)', $list);
        self::assertStringContainsString(\count($turkce->outcomes).' kazanım', $list);

        $client->request('GET', '/yonetim/programlar/'.$turkceProgram->getId()->toRfc4122());
        self::assertResponseIsSuccessful();
        $show = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Kaynak: TYMM-2026 (otomatik)', $show);
        self::assertStringContainsString('T.D.5.3', $show);
        $firstThemeCount = substr_count($show, 'data-official-code=');
        self::assertGreaterThanOrEqual(20, $firstThemeCount);
        self::assertStringContainsString('ayrıca: Tema', $show);

        $client->request('GET', '/yonetim/programlar/'.$fenProgram->getId()->toRfc4122());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Süreç bileşenleri', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('FB.5.1.1', (string) $client->getResponse()->getContent());

        $subjectId = $turkceProgram->getSubject()->getId()->toRfc4122();
        $draftLabel = '['.$turkce->subjectCode.'] tur_t_d_5_3';
        $client->request('GET', '/yonetim/icerikler/yeni');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($draftLabel, (string) $client->getResponse()->getContent());
        $client->request('GET', '/yonetim/bolum/simulasyonlar/yeni');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($draftLabel, (string) $client->getResponse()->getContent());
        $client->request('GET', '/yonetim/sorular/yeni?subject_id='.$subjectId.'&grade=5');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('tur_t_d_5_3', (string) $client->getResponse()->getContent());

        self::ensureKernelShutdown();
        self::bootKernel();
        $programs = static::getContainer()->get(CurriculumProgramManager::class);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(CurriculumProgramManager::class, $programs);
        self::assertInstanceOf(UserRepository::class, $users);
        $super = $users->findOneActiveVerifiedSuperAdmin();
        self::assertInstanceOf(User::class, $super);
        $fresh = static::getContainer()->get(CurriculumProgramRepository::class);
        self::assertInstanceOf(CurriculumProgramRepository::class, $fresh);
        $published = $fresh->findOneById($turkceProgram->getId());
        self::assertInstanceOf(CurriculumProgram::class, $published);
        $programs->publish($published, $super, 'g86c_publish');

        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->authenticate($client, $adminEmail);
        $client->request('GET', '/yonetim/icerikler/yeni');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($draftLabel, (string) $client->getResponse()->getContent());
        $client->request('GET', '/yonetim/bolum/simulasyonlar/yeni');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($draftLabel, (string) $client->getResponse()->getContent());
        $client->request('GET', '/yonetim/sorular/yeni?subject_id='.$subjectId.'&grade=5');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('tur_t_d_5_3', (string) $client->getResponse()->getContent());
    }

    /**
     * @return array{0: OfficialTymmProgramDocument, 1: OfficialTymmProgramDocument}
     */
    private function importCopies(string $suffix): array
    {
        $loader = new OfficialTymmProgramYamlLoader();
        $importer = static::getContainer()->get(OfficialTymmImportService::class);
        self::assertInstanceOf(OfficialTymmImportService::class, $importer);
        $documents = [];
        $paths = [];
        $tmp = sys_get_temp_dir().'/g86c-'.$suffix;
        foreach (['turkce/grade-5.yaml', 'fen_bilimleri/grade-5.yaml'] as $relative) {
            $raw = Yaml::parseFile(\dirname(__DIR__, 3).'/'.OfficialTymmProgramYamlLoader::RELATIVE_DIR.'/'.$relative);
            self::assertIsArray($raw);
            $short = substr((string) $raw['program']['code'], 0, (int) strpos((string) $raw['program']['code'], '_grade'));
            $code = 'g86c_'.$short.$suffix;
            $raw['subject_code'] = $code;
            $raw['subject_name'] = 'G86C '.$raw['subject_name'].' '.$suffix;
            $raw['program']['code'] = $code.'_grade'.$raw['program']['grade_level'];
            $dir = $tmp.'/'.$code;
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            $path = $dir.'/'.basename($relative);
            file_put_contents($path, Yaml::dump($raw, 10, 2));
            $documents[$code.'/'.basename($relative)] = $loader->loadFile($path);
            $paths[] = $path;
        }
        $plan = $importer->plan($documents, $paths);
        $importer->apply($documents, $paths, $plan['plan']);

        return [array_values($documents)[0], array_values($documents)[1]];
    }

    private function programFor(OfficialTymmProgramDocument $document): CurriculumProgram
    {
        $subjects = static::getContainer()->get(SubjectRepository::class);
        $programs = static::getContainer()->get(CurriculumProgramRepository::class);
        self::assertInstanceOf(SubjectRepository::class, $subjects);
        self::assertInstanceOf(CurriculumProgramRepository::class, $programs);
        $subject = $subjects->findOneByCode($document->subjectCode);
        self::assertNotNull($subject);
        $program = $programs->findOneByIdentity($subject, GradeLevel::from($document->gradeLevel), $document->programCode, $document->programVersion);
        self::assertInstanceOf(CurriculumProgram::class, $program);

        return $program;
    }

    private function persistUser(string $email, UserRole $role): User
    {
        $factory = static::getContainer()->get(UserFactory::class);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        self::assertInstanceOf(UserRepository::class, $users);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, self::PASSWORD, 'Ad', 'Soyad', $initial);
        if ($role->isPrivilegedBootstrapRole()) {
            $user->addGlobalRole($role);
        }
        $user->markEmailVerified(new \DateTimeImmutable('now'));
        $user->transitionTo(UserStatus::Active);
        $users->save($user);

        return $user;
    }

    private function ensureSuperAdmin(): void
    {
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        if ($users->findOneActiveVerifiedSuperAdmin() instanceof User) {
            return;
        }
        $this->persistUser('g86c-sa@example.com', UserRole::SuperAdmin);
    }

    private function authenticate(KernelBrowser $client, string $email): void
    {
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $user = $users->findOneByEmail($email);
        self::assertInstanceOf(User::class, $user);
        $client->loginUser($user);
    }
}
