<?php

declare(strict_types=1);

namespace App\Tests\DataImport;

use App\DataImport\EnglishTopicRepair;
use App\DataImport\TymmCatalogImport;
use App\Dto\CatalogSourceAttribution;
use App\Entity\CatalogTopic;
use App\Entity\CatalogUnit;
use App\Enum\CatalogPublicationStatus;
use App\Repository\CatalogTopicRepository;
use App\Repository\CatalogUnitRepository;
use App\Service\CurriculumImport\OfficialTymmProgramYamlLoader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * İngilizce derslerinde konular temanın alt temalarıdır; eski (satır satır) konular güvenle arşivlenir.
 */
final class EnglishTopicRepairTest extends KernelTestCase
{
    private const CODE = 'ingilizce_grade12_tymm';

    public function testSubThemesBecomeTopics(): void
    {
        self::assertSame(
            ['People, places and rules at school', 'School clubs', 'Countries', 'National days and celebrations'],
            TymmCatalogImport::englishSubThemes(['SCHOOL LIFE:', 'Sub-Themes: People, places and rules at school; school clubs; countries; national days and celebrations.', 'Target Vocabulary in Use:']),
        );
        self::assertSame(['Planet Earth', 'Holidays'], TymmCatalogImport::englishSubThemes(['Sub-theme: Planet Earth; holidays']));
        self::assertSame(['Tema'], TymmCatalogImport::topicTitles('ingilizce', ['Target Vocabulary in Use:'], 'Tema'));
        self::assertSame(['A', 'B'], TymmCatalogImport::topicTitles('turkce', ['A', 'B'], 'Tema'));
    }

    public function testImportUsesSubThemesAndRepairArchivesOnlyUnusedOldLines(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $loader = new OfficialTymmProgramYamlLoader();
        $dir = \dirname(__DIR__, 2).'/'.OfficialTymmProgramYamlLoader::RELATIVE_DIR;
        $programs = ['ingilizce/grade-12.yaml' => $loader->loadFile($dir.'/ingilizce/grade-12.yaml')];
        $theme = $programs['ingilizce/grade-12.yaml']->themes[0];
        $wanted = TymmCatalogImport::englishSubThemes($theme['contentFramework']);
        self::assertNotEmpty($wanted);

        $import = $container->get(TymmCatalogImport::class);
        self::assertInstanceOf(TymmCatalogImport::class, $import);
        $import->apply($programs, 5);

        $units = $container->get(CatalogUnitRepository::class);
        $topics = $container->get(CatalogTopicRepository::class);
        self::assertInstanceOf(CatalogUnitRepository::class, $units);
        self::assertInstanceOf(CatalogTopicRepository::class, $topics);
        $unit = $units->findOneBySourceIdentity(TymmCatalogImport::SOURCE_VERSION, 'tymm-'.$theme['tymmUnitId'], 1);
        self::assertInstanceOf(CatalogUnit::class, $unit);
        self::assertSame($wanted, $this->liveNames($topics, $unit));

        $repair = $container->get(EnglishTopicRepair::class);
        self::assertInstanceOf(EnglishTopicRepair::class, $repair);
        self::assertSame(['units' => 0, 'archive' => 0, 'create' => 0, 'kept' => 0], $repair->preview($programs));

        // Eski hatalı aktarımın izini taklit et: iki satır-konu ekle, birine öğrenci ilerlemesi bağla; bir alt temayı arşivle.
        $em = $container->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $now = new \DateTimeImmutable();
        $bogus = [];
        foreach (['Target Vocabulary in Use', 'Target Grammatical Structures in Use'] as $i => $name) {
            $topic = CatalogTopic::createDraft($unit, $name, 'eski-satir-'.$i, null, 90 + $i, null, $now, null, new CatalogSourceAttribution('tymm-test-old-'.$i, TymmCatalogImport::SOURCE_VERSION, TymmCatalogImport::SOURCE_URL, 1));
            $topic->publish($now);
            $em->persist($topic);
            $bogus[] = $topic;
        }
        $first = $topics->findOneBy(['unit' => $unit, 'name' => $wanted[0]]);
        self::assertInstanceOf(CatalogTopic::class, $first);
        $first->archive($now);
        $em->flush();
        $student = $this->student();
        $em->getConnection()->insert('student_topic_progress', [
            'topic_id' => $bogus[1]->getId()->toRfc4122(), 'subject_slug' => 's', 'unit_slug' => 'u', 'topic_slug' => 't', 'topic_name' => 'n', 'subject_name' => 'İngilizce',
            'first_seen_at' => $now->format('Y-m-d H:i:s'), 'last_seen_at' => $now->format('Y-m-d H:i:s'), 'user_id' => $student->getId()->toBinary(),
        ]);

        self::assertSame(['units' => 1, 'archive' => 1, 'create' => 1, 'kept' => 1], $repair->preview($programs));
        self::assertSame(['units' => 1, 'archive' => 1, 'create' => 1, 'kept' => 1], $repair->apply($programs));

        $em->clear();
        $unit = $units->findOneBySourceIdentity(TymmCatalogImport::SOURCE_VERSION, 'tymm-'.$theme['tymmUnitId'], 1);
        self::assertInstanceOf(CatalogUnit::class, $unit);
        $live = $this->liveNames($topics, $unit);
        foreach ($wanted as $name) {
            self::assertContains($name, $live);
        }
        self::assertContains('Target Grammatical Structures in Use', $live, 'Öğrenci ilerlemesi bağlı satır korunur.');
        self::assertNotContains('Target Vocabulary in Use', $live);
        $second = $repair->preview($programs);
        self::assertSame(0, $second['archive']);
        self::assertSame(0, $second['create']);
    }

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $c = $em->getConnection();
        $c->executeStatement("DELETE FROM student_topic_progress WHERE subject_name = 'İngilizce' AND topic_name = 'n'");
        $c->executeStatement("DELETE FROM users WHERE email LIKE 'eng-repair-%'");
        $c->executeStatement("DELETE t FROM catalog_topics t JOIN catalog_units u ON t.unit_id = u.id JOIN catalog_subjects s ON u.subject_id = s.id WHERE s.source_version = 'TYMM-2026' AND s.source_code = ?", [self::CODE]);
        $c->executeStatement("DELETE u FROM catalog_units u JOIN catalog_subjects s ON u.subject_id = s.id WHERE s.source_version = 'TYMM-2026' AND s.source_code = ?", [self::CODE]);
        $c->executeStatement("DELETE FROM catalog_subjects WHERE source_version = 'TYMM-2026' AND source_code = ?", [self::CODE]);
        parent::tearDown();
    }

    /**
     * @return list<string>
     */
    private function liveNames(CatalogTopicRepository $topics, CatalogUnit $unit): array
    {
        return array_values(array_map(
            static fn (CatalogTopic $topic): string => $topic->getName(),
            array_filter($topics->findByUnitOrdered($unit), static fn (CatalogTopic $topic): bool => CatalogPublicationStatus::Archived !== $topic->getStatus()),
        ));
    }

    private function student(): \App\Entity\User
    {
        $factory = static::getContainer()->get(\App\Service\UserFactory::class);
        self::assertInstanceOf(\App\Service\UserFactory::class, $factory);

        return $factory->createAndPersist('eng-repair-'.bin2hex(random_bytes(3)).'@example.com', 'Guclu-Parola-123!', 'E', 'R', \App\Enum\UserRole::Student);
    }
}
