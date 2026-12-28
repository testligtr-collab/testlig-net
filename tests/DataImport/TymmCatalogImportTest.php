<?php

declare(strict_types=1);

namespace App\Tests\DataImport;

use App\DataImport\TymmCatalogImport;
use App\Entity\CatalogSubject;
use App\Enum\CatalogPublicationStatus;
use App\Enum\GradeLevel;
use App\Repository\CatalogSubjectRepository;
use App\Service\CatalogWriteService;
use App\Service\CurriculumImport\OfficialTymmProgramYamlLoader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TymmCatalogImportTest extends KernelTestCase
{
    private const CODES = ['kimya_grade11_tymm', 'cografya_grade11_tymm'];

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $c = $em->getConnection();
        $in = "('".implode("','", self::CODES)."')";
        $c->executeStatement("DELETE t FROM catalog_topics t JOIN catalog_units u ON t.unit_id = u.id JOIN catalog_subjects s ON u.subject_id = s.id WHERE s.source_version = 'TYMM-2026' AND s.source_code IN ".$in);
        $c->executeStatement("DELETE u FROM catalog_units u JOIN catalog_subjects s ON u.subject_id = s.id WHERE s.source_version = 'TYMM-2026' AND s.source_code IN ".$in);
        $c->executeStatement("DELETE FROM catalog_subjects WHERE source_version = 'TYMM-2026' AND source_code IN ".$in);
        parent::tearDown();
    }

    public function testBuildsPublishedSubjectsInBatchesOnceAndCanBeDeactivated(): void
    {
        self::bootKernel();
        $import = static::getContainer()->get(TymmCatalogImport::class);
        self::assertInstanceOf(TymmCatalogImport::class, $import);
        $loader = new OfficialTymmProgramYamlLoader();
        $dir = \dirname(__DIR__, 2).'/'.OfficialTymmProgramYamlLoader::RELATIVE_DIR;
        $programs = [
            'kimya/grade-11.yaml' => $loader->loadFile($dir.'/kimya/grade-11.yaml'),
            'cografya/grade-11.yaml' => $loader->loadFile($dir.'/cografya/grade-11.yaml'),
        ];

        $preview = $import->preview($programs);
        self::assertSame(2, $preview['subjects']);
        self::assertSame(\count($programs['kimya/grade-11.yaml']->themes) + \count($programs['cografya/grade-11.yaml']->themes), $preview['units']);

        self::assertSame(['created' => 1, 'skipped' => 0, 'remaining' => 1], $import->apply($programs, 1));
        self::assertSame(['created' => 1, 'skipped' => 0, 'remaining' => 0], $import->apply($programs, 1));
        self::assertSame(['created' => 0, 'skipped' => 0, 'remaining' => 0], $import->apply($programs, 5));
        self::assertSame(2, $import->preview($programs)['existing']);

        $subjects = static::getContainer()->get(CatalogSubjectRepository::class);
        self::assertInstanceOf(CatalogSubjectRepository::class, $subjects);
        $chemistry = $subjects->findOneBySourceIdentity('TYMM-2026', 'kimya_grade11_tymm', 1);
        self::assertInstanceOf(CatalogSubject::class, $chemistry);
        self::assertSame('Kimya', $chemistry->getName());
        self::assertSame(GradeLevel::Grade11, $chemistry->getGradeLevel());
        self::assertSame(CatalogPublicationStatus::Published, $chemistry->getStatus());

        // Aktif/pasif: archived subjects can be reactivated (and only they can).
        $writer = static::getContainer()->get(CatalogWriteService::class);
        self::assertInstanceOf(CatalogWriteService::class, $writer);
        self::assertSame(CatalogPublicationStatus::Archived, $writer->archiveSubject($chemistry->getId())->getStatus());
        self::assertSame(CatalogPublicationStatus::Published, $writer->reactivateSubject($chemistry->getId())->getStatus());
        $this->expectException(\App\Exception\CatalogException::class);
        $writer->reactivateSubject($chemistry->getId());
    }
}
