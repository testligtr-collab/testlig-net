<?php

declare(strict_types=1);

namespace App\Question\Pool;

use App\Dto\SecurityAuditContext;
use App\Entity\Question;
use App\Entity\QuestionAnswerKey;
use App\Entity\QuestionRevision;
use App\Entity\StoredMediaAsset;
use App\Entity\User;
use App\Enum\QuestionScope;
use App\Enum\QuestionSourceType;
use App\Enum\QuestionStatus;
use App\Enum\QuestionType;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\StoredMediaAssetScope;
use App\Enum\StoredMediaAssetStatus;
use App\Enum\StoredMediaScanStatus;
use App\Exception\QuestionException;
use App\Question\Answer\QuestionAnswerIntegrityHasher;
use App\Question\Image\QuestionImageInspector;
use App\Question\Image\QuestionImageRegistrar;
use App\Question\Image\QuestionImageStoreResolver;
use App\Question\Image\StagedQuestionImage;
use App\Repository\QuestionAnswerKeyRepository;
use App\Repository\QuestionRevisionAlignmentRepository;
use App\Repository\QuestionRevisionOptionRepository;
use App\Repository\QuestionRevisionRepository;
use App\Repository\StoredMediaAssetRepository;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\QuestionManager;
use App\Service\SecurityAuditRecorder;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Görev 83 PR D: Super Admin copies a published institution question into the platform
 * "Soru havuzu" as a new draft. The source stays where it is; the copy remembers its
 * source in revision.source_reference ("kopya:kurum:<uuid>") and goes through the normal
 * review and publish flow.
 */
final class QuestionPoolCopier
{
    public const SOURCE_PREFIX = 'kopya:kurum:';

    public function __construct(
        private readonly QuestionManager $questions,
        private readonly QuestionRevisionRepository $revisions,
        private readonly QuestionRevisionOptionRepository $options,
        private readonly QuestionAnswerKeyRepository $answerKeys,
        private readonly QuestionRevisionAlignmentRepository $alignments,
        private readonly QuestionAnswerIntegrityHasher $integrity,
        private readonly ActiveVerifiedUserPolicy $actors,
        private readonly SecurityAuditRecorder $audit,
        private readonly Connection $connection,
        private readonly StoredMediaAssetRepository $media,
        private readonly QuestionImageStoreResolver $imageStores,
        private readonly QuestionImageRegistrar $imageRegistrar,
    ) {
    }

    public function canCopy(User $actor): bool
    {
        return $this->actors->isActiveVerifiedSuperAdmin($actor);
    }

    public function alreadyCopied(Question $source): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM question_revisions WHERE source_reference = ? LIMIT 1',
            [self::SOURCE_PREFIX.$source->getId()->toRfc4122()],
        );
    }

    /**
     * Same normalized stem text and the same set of option texts in a platform question of the same
     * subject and grade (archived questions do not count).
     *
     * @param list<mixed> $optionContents
     */
    public function existsInPool(Question $source, mixed $stem, array $optionContents): bool
    {
        return null !== $this->poolTwin($source, $stem, $optionContents);
    }

    /**
     * The platform question that matches this institution question (current revision), if any.
     *
     * @return array{id: Uuid, published: bool}|null
     */
    public function poolTwinOf(Question $source): ?array
    {
        $revision = $this->revisions->findForQuestionNumber($source, $source->getCurrentRevisionNumber());
        if (!$revision instanceof QuestionRevision) {
            return null;
        }
        $options = [];
        foreach ($this->options->findByRevision($revision) as $option) {
            $options[] = $option->getContent();
        }

        return $this->poolTwin($source, $revision->getStemContent(), $options);
    }

    /**
     * @param list<mixed> $optionContents
     *
     * @return array{id: Uuid, published: bool}|null
     */
    private function poolTwin(Question $source, mixed $stem, array $optionContents): ?array
    {
        $wanted = self::fingerprint($stem, $optionContents);
        if (null === $wanted) {
            return null;
        }
        $rows = $this->connection->fetchAllAssociative(
            "SELECT r.id AS revision_id, r.stem_content AS stem, q.id AS question_id, q.status AS status
             FROM questions q
             INNER JOIN question_revisions r ON r.question_id = q.id AND r.revision_number = q.current_revision_number
             WHERE q.scope = 'platform' AND q.status <> 'archived' AND q.subject_id = ? AND q.grade_level = ?",
            [$source->getSubject()->getId()->toBinary(), $source->getGradeLevel()->value],
            [\Doctrine\DBAL\ParameterType::BINARY, \Doctrine\DBAL\ParameterType::INTEGER],
        );
        foreach ($rows as $row) {
            $candidateStem = json_decode((string) $row['stem'], true);
            if (self::text($candidateStem) !== self::text($stem)) {
                continue;
            }
            $options = [];
            foreach ($this->connection->fetchFirstColumn('SELECT content FROM question_revision_options WHERE revision_id = ?', [$row['revision_id']], [\Doctrine\DBAL\ParameterType::BINARY]) as $content) {
                $options[] = json_decode((string) $content, true);
            }
            if (self::fingerprint($candidateStem, $options) === $wanted) {
                return ['id' => Uuid::fromBinary((string) $row['question_id']), 'published' => 'published' === $row['status']];
            }
        }

        return null;
    }

    /**
     * @param list<mixed> $optionContents
     */
    private static function fingerprint(mixed $stem, array $optionContents): ?string
    {
        $stemText = self::text($stem);
        if ('' === $stemText) {
            return null;
        }
        $options = array_map(self::text(...), $optionContents);
        sort($options);

        return hash('sha256', $stemText."\n".implode("\n", $options));
    }

    /** Lower-cased visible text of a structured content tree, whitespace collapsed. */
    private static function text(mixed $content): string
    {
        $parts = [];
        $walk = static function (mixed $node) use (&$walk, &$parts): void {
            if (\is_string($node)) {
                return;
            }
            if (!\is_array($node)) {
                return;
            }
            foreach ($node as $key => $value) {
                if (\is_string($value) && \in_array($key, ['text', 'latex'], true)) {
                    $parts[] = $value;
                } elseif (\is_array($value)) {
                    $walk($value);
                }
            }
        };
        $walk($content);
        $text = mb_strtolower(implode(' ', $parts), 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * @throws QuestionPoolCopyException
     */
    public function copyToPlatform(User $actor, Question $source): Question
    {
        if (!$this->canCopy($actor)) {
            throw new QuestionPoolCopyException('Bu işlem yalnız süper admin içindir.');
        }
        if (QuestionScope::Institution !== $source->getScope() || null === $source->getInstitution()) {
            throw new QuestionPoolCopyException('Yalnız kurum soruları havuza kopyalanır.');
        }
        if (QuestionStatus::Published !== $source->getStatus()) {
            throw new QuestionPoolCopyException('Yalnız yayımlanmış kurum soruları kopyalanır.');
        }
        if ($this->alreadyCopied($source)) {
            throw new QuestionPoolCopyException('Bu soru daha önce havuza kopyalandı.');
        }
        $revision = $this->revisions->findForQuestionNumber($source, $source->getCurrentRevisionNumber());
        if (!$revision instanceof QuestionRevision) {
            throw new QuestionPoolCopyException('Sorunun güncel sürümü bulunamadı.');
        }
        $optionSpecs = [];
        foreach ($this->options->findByRevision($revision) as $option) {
            $optionSpecs[] = ['stableKey' => $option->getStableKey(), 'content' => $option->getContent(), 'position' => $option->getPosition()];
        }
        $stem = $revision->getStemContent();
        // "Siteden almışsa zaten var desin" (Hüseyin, 31.12.2026): a question whose text and options
        // already exist in the platform pool for the same subject and grade is not copied again.
        if ($this->existsInPool($source, $stem, array_column($optionSpecs, 'content'))) {
            throw new QuestionPoolCopyException('Bu soru havuzda zaten var; tekrar kopyalanmadı.');
        }
        $explanation = $revision->getExplanationContent();
        $mediaIds = self::mediaIds($stem);
        if (\is_array($explanation)) {
            $mediaIds = [...$mediaIds, ...self::mediaIds($explanation)];
        }
        foreach ($optionSpecs as $option) {
            $mediaIds = [...$mediaIds, ...self::mediaIds($option['content'])];
        }
        $key = $this->answerKeys->findOneByRevision($revision);
        if (!$key instanceof QuestionAnswerKey) {
            throw new QuestionPoolCopyException('Sorunun cevap anahtarı yok.');
        }
        try {
            $this->integrity->verify($key->getAnswerIntegrityHmac(), $key->getAnswerPayload(), $key->getAnswerType(), $revision->getId());
        } catch (QuestionException) {
            throw new QuestionPoolCopyException('Cevap anahtarı doğrulanamadı.');
        }
        $payload = $key->getAnswerPayload();
        $answer = match ($revision->getType()) {
            QuestionType::SingleChoice => ['correctStableKey' => $payload['correctStableKey'] ?? null],
            QuestionType::MultipleChoice => ['correctStableKeys' => $payload['correctStableKeys'] ?? []],
            QuestionType::TrueFalse => ['correct' => $payload['correct'] ?? null],
            default => throw new QuestionPoolCopyException('Bu soru tipi şimdilik kopyalanamaz.'),
        };
        $alignments = [];
        foreach ($this->alignments->findByRevision($revision) as $alignment) {
            $alignments[] = ['learningOutcome' => $alignment->getLearningOutcome(), 'isPrimary' => $alignment->isPrimary()];
        }

        // Images: each source image is read and staged again as a new platform asset, so the
        // copy never points at the institution's file. The new asset goes through the normal scan.
        $staged = [];
        $map = [];
        try {
            foreach (array_values(array_unique($mediaIds)) as $mediaId) {
                $image = $this->stageCopy($actor, $source, $mediaId);
                $staged[] = $image;
                $map[$mediaId] = $image->assetId->toRfc4122();
            }
        } catch (\Throwable $error) {
            foreach ($staged as $image) {
                $this->imageRegistrar->discard($image);
            }
            if ($error instanceof QuestionPoolCopyException) {
                throw $error;
            }
            throw new QuestionPoolCopyException('Sorunun görseli kopyalanamadı.');
        }
        if ([] !== $map) {
            $stem = self::remap($stem, $map);
            $explanation = \is_array($explanation) ? self::remap($explanation, $map) : null;
            foreach ($optionSpecs as $index => $option) {
                $optionSpecs[$index]['content'] = self::remap($option['content'], $map);
            }
        }

        try {
            $copy = $this->imageRegistrar->finishAll($staged, fn (): Question => $this->questions->createDraftQuestion(
                $actor,
                QuestionScope::Platform,
                null,
                $source->getSubject(),
                $source->getGradeLevel(),
                $revision->getType(),
                $stem,
                $explanation,
                $optionSpecs,
                $answer,
                $alignments,
                $revision->getDifficulty(),
                'pool_copy_institution',
                $revision->getEstimatedSeconds(),
                QuestionSourceType::Original,
                self::SOURCE_PREFIX.$source->getId()->toRfc4122(),
                images: $staged,
            ));
        } catch (QuestionException $exception) {
            throw new QuestionPoolCopyException('Soru kopyalanamadı: '.$exception->getMessage());
        }

        $this->audit->record(new SecurityAuditContext(
            action: SecurityAuditAction::QuestionCopiedToPool,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            subjectUser: null,
            metadata: [
                'source' => 'question_pool_copier',
                'reason_code' => 'pool_copy_institution',
                'question_id' => $copy->getId()->toRfc4122(),
                'source_question_id' => $source->getId()->toRfc4122(),
                'institution_id' => $source->getInstitution()->getId()->toRfc4122(),
            ],
            captureRequestHashes: false,
        ));

        return $copy;
    }

    private function stageCopy(User $actor, Question $source, string $mediaId): StagedQuestionImage
    {
        $asset = Uuid::isValid($mediaId) ? $this->media->find(Uuid::fromString($mediaId)) : null;
        $institution = $source->getInstitution();
        if (!$asset instanceof StoredMediaAsset
            || StoredMediaAssetScope::Institution !== $asset->getScope()
            || null === $institution
            || !$asset->getInstitution()?->getId()->equals($institution->getId())) {
            throw new QuestionPoolCopyException('Sorunun görseli bu kuruma ait değil.');
        }
        if (StoredMediaAssetStatus::Ready !== $asset->getStatus() || StoredMediaScanStatus::Clean !== $asset->getScanStatus()) {
            throw new QuestionPoolCopyException('Sorunun görseli henüz taranmadı; sonra yeniden dene.');
        }
        $copy = $this->imageStores->storeFor($asset->getStorageProvider())->read($asset->getStorageKey(), QuestionImageInspector::MAX_BYTES);
        try {
            $bytes = file_get_contents($copy->path());
        } finally {
            $copy->delete();
        }
        if (!\is_string($bytes) || hash('sha256', $bytes) !== $asset->getContentSha256()) {
            throw new QuestionPoolCopyException('Sorunun görseli okunamadı.');
        }

        return $this->imageRegistrar->stage($actor, QuestionScope::Platform, null, $bytes, $asset->getMimeType());
    }

    /**
     * @param array<mixed> $document
     *
     * @return list<string>
     */
    private static function mediaIds(array $document): array
    {
        $ids = [];
        $blocks = $document['blocks'] ?? [];
        if (!\is_array($blocks)) {
            return [];
        }
        foreach ($blocks as $block) {
            if (\is_array($block) && 'image_reference' === ($block['type'] ?? null) && \is_string($block['mediaId'] ?? null)) {
                $ids[] = $block['mediaId'];
            }
        }

        return $ids;
    }

    /**
     * @param array<mixed>          $document
     * @param array<string, string> $map
     *
     * @return array<mixed>
     */
    private static function remap(array $document, array $map): array
    {
        $blocks = $document['blocks'] ?? null;
        if (!\is_array($blocks)) {
            return $document;
        }
        foreach ($blocks as $index => $block) {
            if (\is_array($block) && 'image_reference' === ($block['type'] ?? null) && \is_string($block['mediaId'] ?? null) && isset($map[$block['mediaId']])) {
                $blocks[$index]['mediaId'] = $map[$block['mediaId']];
            }
        }
        $document['blocks'] = $blocks;

        return $document;
    }
}
