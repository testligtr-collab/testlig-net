<?php

declare(strict_types=1);

namespace App\Service\PersonalWorkspace;

use App\Dto\SecurityAuditContext;
use App\Entity\Institution;
use App\Enum\InstitutionStatus;
use App\Enum\InstitutionType;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\StoredMediaStorageProvider;
use App\Question\Image\QuestionImageStoreResolver;
use App\Security\InstitutionAuthorizationCacheInvalidator;
use App\Service\SecurityAuditRecorder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Görev 83 (Hüseyin, 24.12.2026): a personal teacher workspace that stayed closed for
 * PersonalTeacherWorkspace::PURGE_AFTER_DAYS days is purged.
 *
 * Deleted: tests and questions that no student ever started, and the question images no
 * remaining question uses. Kept: everything a student result points to (the database
 * refuses those deletes with RESTRICT foreign keys, so a row in use is skipped, never forced),
 * classrooms and memberships. The workspace then becomes archived and cannot be reopened.
 */
final class PersonalWorkspacePurger
{
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entityManager,
        private readonly QuestionImageStoreResolver $imageStores,
        private readonly SecurityAuditRecorder $audit,
        private readonly InstitutionAuthorizationCacheInvalidator $authCache,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return list<Institution>
     */
    public function due(): array
    {
        /** @var list<Institution> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Institution::class, 'i')
            ->andWhere('i.type = :type')->setParameter('type', InstitutionType::Personal)
            ->andWhere('i.status = :status')->setParameter('status', InstitutionStatus::Suspended)
            ->andWhere('i.closurePurgeAfter IS NOT NULL')
            ->andWhere('i.closurePurgeAfter <= :now')->setParameter('now', \DateTimeImmutable::createFromInterface($this->clock->now()))
            ->orderBy('i.closurePurgeAfter', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return array{deleted_tests: int, deleted_questions: int, kept_questions: int, deleted_images: int}
     */
    public function purge(Institution $institution): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $purgeAfter = $institution->getClosurePurgeAfter();
        if (InstitutionType::Personal !== $institution->getType()
            || InstitutionStatus::Suspended !== $institution->getStatus()
            || null === $purgeAfter
            || $purgeAfter > $now) {
            throw new PersonalWorkspaceException('Bu alan henüz silinemez.');
        }
        $id = $institution->getId()->toBinary();

        $deletedTests = 0;
        foreach ($this->connection->fetchFirstColumn('SELECT id FROM assessments WHERE institution_id = ?', [$id]) as $assessmentId) {
            $deletedTests += $this->tryDelete('DELETE FROM assessments WHERE id = ?', [$assessmentId]);
        }

        $deletedQuestions = 0;
        $keptQuestions = 0;
        $mediaIds = [];
        foreach ($this->connection->fetchFirstColumn('SELECT id FROM questions WHERE institution_id = ?', [$id]) as $questionId) {
            $found = $this->mediaIdsForQuestion((string) $questionId);
            if (1 === $this->tryDelete('DELETE FROM questions WHERE id = ?', [$questionId])) {
                ++$deletedQuestions;
                $mediaIds = [...$mediaIds, ...$found];
            } else {
                ++$keptQuestions;
            }
        }

        $deletedImages = 0;
        foreach (array_values(array_unique($mediaIds)) as $mediaId) {
            $deletedImages += $this->deleteImageIfUnused($mediaId, $id);
        }

        $this->entityManager->wrapInTransaction(function () use ($institution, $now, $deletedTests, $deletedQuestions, $keptQuestions, $deletedImages): void {
            $institution->transitionTo(InstitutionStatus::Archived, $now);
            $institution->scheduleClosurePurge(null, $now);
            $this->audit->record(new SecurityAuditContext(
                action: SecurityAuditAction::PersonalWorkspacePurged,
                actorType: SecurityAuditActorType::Cli,
                outcome: SecurityAuditOutcome::Success,
                metadata: [
                    'source' => 'personal_workspace_purger',
                    'reason_code' => 'personal_workspace_purge',
                    'institution_id' => $institution->getId()->toRfc4122(),
                    'new_status' => InstitutionStatus::Archived->value,
                    'deleted_tests' => $deletedTests,
                    'deleted_questions' => $deletedQuestions,
                    'kept_questions' => $keptQuestions,
                    'deleted_images' => $deletedImages,
                ],
                captureRequestHashes: false,
            ), false);
            $this->entityManager->flush();
        });
        $this->authCache->invalidateInstitution($institution->getId());

        return [
            'deleted_tests' => $deletedTests,
            'deleted_questions' => $deletedQuestions,
            'kept_questions' => $keptQuestions,
            'deleted_images' => $deletedImages,
        ];
    }

    /**
     * @param list<mixed> $params
     */
    private function tryDelete(string $sql, array $params): int
    {
        $this->connection->beginTransaction();
        try {
            $count = (int) $this->connection->executeStatement($sql, $params);
            $this->connection->commit();

            return $count > 0 ? 1 : 0;
        } catch (DbalException) {
            $this->connection->rollBack();

            return 0;
        }
    }

    /**
     * @return list<string>
     */
    private function mediaIdsForQuestion(string $questionId): array
    {
        $documents = $this->connection->fetchFirstColumn(
            'SELECT stem_content FROM question_revisions WHERE question_id = ?
             UNION ALL SELECT explanation_content FROM question_revisions WHERE question_id = ? AND explanation_content IS NOT NULL
             UNION ALL SELECT o.content FROM question_revision_options o JOIN question_revisions r ON r.id = o.revision_id WHERE r.question_id = ?',
            [$questionId, $questionId, $questionId],
        );
        $ids = [];
        foreach ($documents as $json) {
            if (\is_string($json) && preg_match_all('/"mediaId"\s*:\s*"([0-9a-f-]{36})"/i', $json, $m)) {
                foreach ($m[1] as $mediaId) {
                    $ids[] = strtolower($mediaId);
                }
            }
        }

        return $ids;
    }

    private function deleteImageIfUnused(string $mediaId, string $institutionBinary): int
    {
        if (!Uuid::isValid($mediaId)) {
            return 0;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT id, storage_provider, storage_key FROM stored_media_assets WHERE id = ? AND institution_id = ?',
            [Uuid::fromString($mediaId)->toBinary(), $institutionBinary],
        );
        if (false === $row) {
            return 0;
        }
        $stillUsed = $this->connection->fetchOne(
            'SELECT 1 FROM question_revisions WHERE CAST(stem_content AS CHAR) LIKE ? OR CAST(explanation_content AS CHAR) LIKE ?
             UNION ALL SELECT 1 FROM question_revision_options WHERE CAST(content AS CHAR) LIKE ? LIMIT 1',
            ['%'.$mediaId.'%', '%'.$mediaId.'%', '%'.$mediaId.'%'],
        );
        if (false !== $stillUsed) {
            return 0;
        }
        if (0 === $this->tryDelete('DELETE FROM stored_media_assets WHERE id = ?', [$row['id']])) {
            return 0;
        }
        $provider = StoredMediaStorageProvider::tryFrom((string) $row['storage_provider']);
        if (null !== $provider) {
            $this->imageStores->storeFor($provider)->deleteQuietly((string) $row['storage_key']);
        }

        return 1;
    }
}
