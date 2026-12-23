<?php

declare(strict_types=1);

namespace App\Tests\Service\CurriculumImport;

use App\Entity\CurriculumProgram;
use App\Entity\User;
use App\Enum\CurriculumStatus;
use App\Enum\GradeLevel;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Exception\CurriculumImportException;
use App\Repository\CurriculumLearningOutcomeRepository;
use App\Repository\CurriculumOutcomeThemeLinkRepository;
use App\Repository\CurriculumProgramRepository;
use App\Repository\CurriculumUnitRepository;
use App\Repository\SubjectRepository;
use App\Repository\UserRepository;
use App\Service\CurriculumImport\OfficialTymmImportService;
use App\Service\CurriculumImport\OfficialTymmProgramDocument;
use App\Service\CurriculumImport\OfficialTymmProgramYamlLoader;
use App\Service\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Uses renamed copies of real program files (own subject and program codes) so that the
 * shared test database does not get the real TYMM subjects.
 */
final class OfficialTymmImportServiceTest extends KernelTestCase
{
    private OfficialTymmImportService $importer;
    private OfficialTymmProgramYamlLoader $loader;
    private string $tmp;
    private string $suffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $importer = static::getContainer()->get(OfficialTymmImportService::class);
        self::assertInstanceOf(OfficialTymmImportService::class, $importer);
        $this->importer = $importer;
        $this->loader = new OfficialTymmProgramYamlLoader();
        $this->suffix = bin2hex(random_bytes(3));
        $this->tmp = sys_get_temp_dir().'/g86-tymm-'.$this->suffix;
        $this->ensureSuperAdmin();
    }

    public function testVerifiedGradeOneProgramIsSkipped(): void
    {
        $path = \dirname(__DIR__, 3).'/'.OfficialTymmProgramYamlLoader::RELATIVE_DIR.'/matematik/grade-1.yaml';
        $plan = $this->importer->plan(['matematik/grade-1.yaml' => $this->loader->loadFile($path)], [$path]);
        self::assertSame(OfficialTymmImportService::STATE_SKIPPED, $plan['rows'][0]['state']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $plan['plan']);
    }

    public function testApplyCreatesDraftProgramsWithThemeLinksAndSecondApplyIsNoop(): void
    {
        [$documents, $paths] = $this->copies(['fen_bilimleri/grade-5.yaml', 'turkce/grade-5.yaml']);
        $plan = $this->importer->plan($documents, $paths);
        self::assertSame([OfficialTymmImportService::STATE_NEW, OfficialTymmImportService::STATE_NEW], array_column($plan['rows'], 'state'));

        $result = $this->importer->apply($documents, $paths, $plan['plan']);
        self::assertSame(2, $result['counts']['ders']);
        self::assertSame(2, $result['counts']['program']);

        $c = static::getContainer();
        $subjects = $c->get(SubjectRepository::class);
        $programs = $c->get(CurriculumProgramRepository::class);
        $units = $c->get(CurriculumUnitRepository::class);
        $outcomes = $c->get(CurriculumLearningOutcomeRepository::class);
        $links = $c->get(CurriculumOutcomeThemeLinkRepository::class);
        self::assertInstanceOf(SubjectRepository::class, $subjects);
        self::assertInstanceOf(CurriculumProgramRepository::class, $programs);
        self::assertInstanceOf(CurriculumUnitRepository::class, $units);
        self::assertInstanceOf(CurriculumLearningOutcomeRepository::class, $outcomes);
        self::assertInstanceOf(CurriculumOutcomeThemeLinkRepository::class, $links);

        foreach ($documents as $document) {
            $subject = $subjects->findOneByCode($document->subjectCode);
            self::assertNotNull($subject);
            $program = $programs->findOneByIdentity($subject, GradeLevel::from($document->gradeLevel), $document->programCode, 'TYMM-2026');
            self::assertInstanceOf(CurriculumProgram::class, $program);
            self::assertSame(CurriculumStatus::Draft, $program->getStatus());
            self::assertSame($document->linkCount(), $links->countForProgram($program));
            foreach ($document->outcomes as $outcome) {
                self::assertNotNull($outcomes->findOneByProgramAndCode($program, $outcome['code']), $outcome['officialCode']);
            }
            foreach ($document->themes as $theme) {
                $unit = $units->findOneByProgramAndCode($program, 'tema_'.$theme['position']);
                self::assertNotNull($unit);
                self::assertSame($theme['title'], $unit->getTitle());
            }
        }

        $turkce = $documents['g86t_tur'.$this->suffix.'/grade-5.yaml'];
        $subject = $subjects->findOneByCode($turkce->subjectCode);
        self::assertNotNull($subject);
        $program = $programs->findOneByIdentity($subject, GradeLevel::Grade5, $turkce->programCode, 'TYMM-2026');
        self::assertNotNull($program);
        $themesWithReading = [];
        foreach ($links->findForProgramOrdered($program) as $link) {
            if ('T.O.5.6' === $link->getOfficialCode()) {
                $themesWithReading[] = $link->getUnit()->getPosition();
                self::assertSame($link->getOutcome()->getUnit()->getPosition(), min($themesWithReading));
            }
        }
        self::assertGreaterThan(1, \count($themesWithReading));

        $second = $this->importer->plan($documents, $paths);
        self::assertSame([OfficialTymmImportService::STATE_EXISTS, OfficialTymmImportService::STATE_EXISTS], array_column($second['rows'], 'state'));
        $again = $this->importer->apply($documents, $paths, $second['plan']);
        self::assertSame(0, $again['counts']['program']);
        self::assertSame([], $again['created']);
    }

    public function testStalePlanIsRejected(): void
    {
        [$documents, $paths] = $this->copies(['sosyal_bilgiler/grade-4.yaml']);
        $plan = $this->importer->plan($documents, $paths);
        file_put_contents($paths[0], "\n", \FILE_APPEND);

        $this->expectException(CurriculumImportException::class);
        $this->importer->apply($documents, $paths, $plan['plan']);
    }

    public function testSubjectNameUsedByAnotherCodeIsAConflict(): void
    {
        [$documents, $paths] = $this->copies(['trafik_guvenligi/grade-4.yaml']);
        $document = array_values($documents)[0];
        $c = static::getContainer();
        $manager = $c->get(\App\Service\SubjectManager::class);
        $users = $c->get(UserRepository::class);
        self::assertInstanceOf(\App\Service\SubjectManager::class, $manager);
        self::assertInstanceOf(UserRepository::class, $users);
        $actor = $users->findOneActiveVerifiedSuperAdmin();
        self::assertInstanceOf(User::class, $actor);
        $manager->create($actor, 'g86x_'.$this->suffix, $document->subjectName, 'g86_test');

        $plan = $this->importer->plan($documents, $paths);
        self::assertSame(OfficialTymmImportService::STATE_CONFLICT, $plan['rows'][0]['state']);
        $result = $this->importer->apply($documents, $paths, $plan['plan']);
        self::assertSame(0, $result['counts']['program']);
    }

    /**
     * @param list<string> $relatives
     *
     * @return array{0: array<string, OfficialTymmProgramDocument>, 1: list<string>}
     */
    private function copies(array $relatives): array
    {
        $documents = [];
        $paths = [];
        foreach ($relatives as $relative) {
            $raw = Yaml::parseFile(\dirname(__DIR__, 3).'/'.OfficialTymmProgramYamlLoader::RELATIVE_DIR.'/'.$relative);
            self::assertIsArray($raw);
            $short = substr((string) $raw['program']['code'], 0, (int) strpos((string) $raw['program']['code'], '_grade'));
            $code = 'g86t_'.$short.$this->suffix;
            $raw['subject_code'] = $code;
            $raw['subject_name'] = 'G86 '.$raw['subject_name'].' '.$this->suffix;
            $raw['program']['code'] = $code.'_grade'.$raw['program']['grade_level'];
            $dir = $this->tmp.'/'.$code;
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            $path = $dir.'/'.basename($relative);
            file_put_contents($path, Yaml::dump($raw, 10, 2));
            $documents[$code.'/'.basename($relative)] = $this->loader->loadFile($path);
            $paths[] = $path;
        }

        return [$documents, $paths];
    }

    private function ensureSuperAdmin(): void
    {
        $c = static::getContainer();
        $users = $c->get(UserRepository::class);
        $factory = $c->get(UserFactory::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(UserFactory::class, $factory);
        if ($users->findOneActiveVerifiedSuperAdmin() instanceof User) {
            return;
        }
        $user = $factory->createAndPersist('g86-tymm-sa@example.com', 'Guclu-Parola-123!', 'A', 'U', UserRole::Student);
        $user->addGlobalRole(UserRole::SuperAdmin);
        $user->markEmailVerified(new \DateTimeImmutable('now'));
        $user->transitionTo(UserStatus::Active);
        $users->save($user);
    }
}
