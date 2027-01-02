<?php

declare(strict_types=1);

namespace App\DataImport;

use App\Dto\CatalogSourceAttribution;
use App\Entity\CatalogTopic;
use App\Entity\CatalogUnit;
use App\Enum\CatalogPublicationStatus;
use App\Repository\CatalogTopicRepository;
use App\Repository\CatalogUnitRepository;
use App\Service\CatalogSlugger;
use App\Service\CurriculumImport\OfficialTymmProgramDocument;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Daha önce aktarılmış İngilizce derslerinde konuları düzeltir (31.12.2026).
 *
 * İlk aktarım İçerik Çerçevesi satırlarının hepsini konu yaptı (kelime listeleri, dil bilgisi örnekleri,
 * “Target … in Use” başlıkları); 5. sınıfta 169 “konu” çıktı. Doğrusu temanın alt temalarıdır.
 *
 * Güvenli: eski konular silinmez, arşivlenir. İçerik, ders, test, video, doküman, soru-cevap ya da öğrenci
 * ilerlemesi bağlı olan eski konuya dokunulmaz. Yeni konular yayımlanmış olarak eklenir; ikinci çalıştırma
 * hiçbir şey değiştirmez.
 */
final class EnglishTopicRepair
{
    private const USAGE_TABLES = [
        'catalog_topic_lessons' => 'catalog_topic_id',
        'catalog_topic_assessments' => 'catalog_topic_id',
        'video_library_items' => 'catalog_topic_id',
        'qna_questions' => 'catalog_topic_id',
        'document_library_items' => 'catalog_topic_id',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Connection $connection,
        private readonly CatalogUnitRepository $units,
        private readonly CatalogTopicRepository $topics,
        private readonly CatalogSlugger $slugger,
    ) {
    }

    /**
     * @param array<string, OfficialTymmProgramDocument> $programs
     *
     * @return array{units: int, archive: int, create: int, kept: int}
     */
    public function preview(array $programs): array
    {
        return $this->run($programs, false);
    }

    /**
     * @param array<string, OfficialTymmProgramDocument> $programs
     *
     * @return array{units: int, archive: int, create: int, kept: int}
     */
    public function apply(array $programs): array
    {
        return $this->connection->transactional(fn (): array => $this->run($programs, true));
    }

    /**
     * @param array<string, OfficialTymmProgramDocument> $programs
     *
     * @return array{units: int, archive: int, create: int, kept: int}
     */
    private function run(array $programs, bool $write): array
    {
        $summary = ['units' => 0, 'archive' => 0, 'create' => 0, 'kept' => 0];
        $now = new \DateTimeImmutable();
        foreach ($programs as $program) {
            if (!str_contains($program->subjectCode, 'ingilizce')) {
                continue;
            }
            foreach ($program->themes as $theme) {
                $unit = $this->units->findOneBySourceIdentity(TymmCatalogImport::SOURCE_VERSION, 'tymm-'.$theme['tymmUnitId'], 1);
                if (!$unit instanceof CatalogUnit) {
                    continue;
                }
                $wanted = TymmCatalogImport::englishSubThemes($theme['contentFramework']);
                if ([] === $wanted) {
                    continue;
                }
                $changed = $this->repairUnit($unit, $wanted, $theme['tymmUnitId'], $now, $write, $summary);
                if ($changed) {
                    ++$summary['units'];
                }
            }
        }
        if ($write) {
            $this->em->flush();
        }

        return $summary;
    }

    /**
     * @param list<string>                                            $wanted
     * @param array{units: int, archive: int, create: int, kept: int} $summary
     */
    private function repairUnit(CatalogUnit $unit, array $wanted, int $tymmUnitId, \DateTimeImmutable $now, bool $write, array &$summary): bool
    {
        $current = array_values(array_filter(
            $this->topics->findByUnitOrdered($unit),
            static fn (CatalogTopic $topic): bool => CatalogPublicationStatus::Archived !== $topic->getStatus(),
        ));
        $currentNames = array_map(static fn (CatalogTopic $topic): string => $topic->getName(), $current);
        if ($currentNames === $wanted) {
            return false;
        }

        $changed = false;
        foreach ($current as $topic) {
            if (\in_array($topic->getName(), $wanted, true)) {
                continue;
            }
            if ($this->isUsed($topic)) {
                ++$summary['kept'];
                continue;
            }
            ++$summary['archive'];
            $changed = true;
            if ($write) {
                $topic->archive($now);
            }
        }

        $position = \count($current);
        foreach ($wanted as $index => $name) {
            if (\in_array($name, $currentNames, true)) {
                continue;
            }
            ++$summary['create'];
            $changed = true;
            if (!$write) {
                continue;
            }
            $slug = $this->slugger->slugify($name, CatalogTopic::SLUG_MAX);
            for ($n = 2; $this->topics->existsSlugForUnit($unit, $slug); ++$n) {
                $slug = $this->slugger->slugify($name.' '.$n, CatalogTopic::SLUG_MAX);
            }
            $code = 'tymm-'.$tymmUnitId.'-a'.($index + 1);
            $topic = CatalogTopic::createDraft(
                $unit,
                $name,
                $slug,
                null,
                ++$position,
                null,
                $now,
                null,
                new CatalogSourceAttribution($code, TymmCatalogImport::SOURCE_VERSION, TymmCatalogImport::SOURCE_URL, 1),
            );
            $topic->publish($now);
            $this->em->persist($topic);
            // Aynı ünitede sonraki slug denetimi bu konuyu görsün.
            $this->em->flush();
        }

        return $changed;
    }

    private function isUsed(CatalogTopic $topic): bool
    {
        $id = $topic->getId()->toBinary();
        foreach (self::USAGE_TABLES as $table => $column) {
            if (false !== $this->connection->fetchOne('SELECT 1 FROM '.$table.' WHERE '.$column.' = ? LIMIT 1', [$id])) {
                return true;
            }
        }

        // Öğrenci ilerlemesi konu kimliğini metin olarak tutar.
        return false !== $this->connection->fetchOne('SELECT 1 FROM student_topic_progress WHERE topic_id = ? LIMIT 1', [$topic->getId()->toRfc4122()]);
    }
}
