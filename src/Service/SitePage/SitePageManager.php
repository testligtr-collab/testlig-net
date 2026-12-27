<?php

declare(strict_types=1);

namespace App\Service\SitePage;

use App\Dto\SecurityAuditContext;
use App\Entity\SitePage;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\SitePageStatus;
use App\Exception\SitePageException;
use App\Repository\SitePageRepository;
use App\Security\AdminAuthorization;
use App\Service\FreshUserLoader;
use App\Service\SecurityAuditRecorder;
use App\Time\UtcInstant;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Manages general site pages under the active verified SuperAdmin gate
 * (`AdminAuthorization::canViewPlannedAdminSections`, the ADMIN_SECTION_ENTRY voter).
 *
 * No author/publisher separation exists for CMS pages in the repo, so none is
 * invented here: the single SuperAdmin creates, previews, publishes and unpublishes.
 * Published rows are never edited in place (V1 has no draft-revision store):
 * unpublish first, edit, then republish under the same immutable URL.
 */
final class SitePageManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SitePageRepository $pages,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly FreshUserLoader $freshUsers,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
    ) {
    }

    public function createDraft(
        User $actor,
        string $title,
        string $slug,
        string $summary,
        string $body,
        ?string $createToken = null,
        ?string $seoTitle = null,
        ?string $seoDescription = null,
        ?string $ogTitle = null,
        ?string $ogDescription = null,
    ): SitePage {
        $actorId = $actor->getId();
        [$title, $summary, $body] = $this->fields($title, $summary, $body);
        $seoTitle = SitePageText::seoPlain($seoTitle, SitePageText::SEO_TITLE_MAX, 'Arama başlığı');
        $seoDescription = SitePageText::seoPlain($seoDescription, SitePageText::SEO_DESCRIPTION_MAX, 'Meta açıklaması');
        $ogTitle = SitePageText::seoPlain($ogTitle, SitePageText::OG_TITLE_MAX, 'Open Graph başlığı');
        $ogDescription = SitePageText::seoPlain($ogDescription, SitePageText::OG_DESCRIPTION_MAX, 'Open Graph açıklaması');
        $explicitSlug = '' !== trim($slug) ? SitePageText::explicitSlug($slug) : null;
        $normalizedToken = $this->normalizeCreateToken($createToken);

        return $this->transactional(function () use ($actorId, $title, $explicitSlug, $summary, $body, $normalizedToken, $seoTitle, $seoDescription, $ogTitle, $ogDescription): SitePage {
            $freshActor = $this->freshActor($actorId);
            if (null !== $normalizedToken && $this->pages->findOneByCreateToken($normalizedToken) instanceof SitePage) {
                throw SitePageException::duplicateSubmission();
            }

            $slug = null !== $explicitSlug
                ? $this->requireFreeExplicitSlug($explicitSlug)
                : $this->uniqueGeneratedSlug(SitePageText::slugFromTitle($title));

            $now = UtcInstant::ensure($this->clock->now());
            $page = SitePage::createDraft($freshActor, $title, $slug, $summary, $body, $now, $normalizedToken, $seoTitle, $seoDescription, $ogTitle, $ogDescription);
            $this->entityManager->persist($page);
            $this->entityManager->flush();

            $pageId = $page->getId()->toRfc4122();
            $this->recordAudit(SecurityAuditAction::SitePageCreated, $freshActor, [
                'resource_type' => 'site_page',
                'resource_id' => $pageId,
                'site_page_id' => $pageId,
                'status' => $page->getStatus()->value,
                'version' => $page->getVersion(),
            ]);
            $this->entityManager->flush();

            return $page;
        });
    }

    /**
     * @param array{seo_title?: ?string, seo_description?: ?string, og_title?: ?string, og_description?: ?string}|null $seoFields null keeps the stored SEO values untouched (fields absent from the submitted form); provided values are validated as plain text, whitespace-only becomes null
     */
    public function update(
        User $actor,
        Uuid $pageId,
        string $title,
        string $slug,
        string $summary,
        string $body,
        ?int $expectedVersion = null,
        ?SitePageStatus $expectedStatus = null,
        ?array $seoFields = null,
    ): SitePage {
        $actorId = $actor->getId();
        [$title, $summary, $body] = $this->fields($title, $summary, $body);
        $normalizedSeo = null;
        if (null !== $seoFields) {
            $normalizedSeo = [];
            if (\array_key_exists('seo_title', $seoFields) || \array_key_exists('seo_description', $seoFields)) {
                $normalizedSeo['seo_title'] = SitePageText::seoPlain($seoFields['seo_title'] ?? null, SitePageText::SEO_TITLE_MAX, 'Arama başlığı');
                $normalizedSeo['seo_description'] = SitePageText::seoPlain($seoFields['seo_description'] ?? null, SitePageText::SEO_DESCRIPTION_MAX, 'Meta açıklaması');
            }
            if (\array_key_exists('og_title', $seoFields) || \array_key_exists('og_description', $seoFields)) {
                $normalizedSeo['og_title'] = SitePageText::seoPlain($seoFields['og_title'] ?? null, SitePageText::OG_TITLE_MAX, 'Open Graph başlığı');
                $normalizedSeo['og_description'] = SitePageText::seoPlain($seoFields['og_description'] ?? null, SitePageText::OG_DESCRIPTION_MAX, 'Open Graph açıklaması');
            }
        }
        $explicitSlug = '' !== trim($slug) ? SitePageText::explicitSlug($slug) : null;

        return $this->transactional(function () use (
            $actorId,
            $pageId,
            $title,
            $explicitSlug,
            $summary,
            $body,
            $expectedVersion,
            $expectedStatus,
            $normalizedSeo,
        ): SitePage {
            $locked = $this->lockPage($pageId);
            $freshActor = $this->freshActor($actorId);
            $this->assertExpectedState($locked, $expectedVersion, $expectedStatus);
            if (!$locked->getStatus()->canEdit()) {
                throw SitePageException::invalidTransition('Yayındaki sayfa doğrudan düzenlenemez; önce yayından kaldırın.');
            }

            $slug = $locked->getSlug();
            if (null !== $explicitSlug && $explicitSlug !== $slug) {
                if ($locked->slugLocked()) {
                    throw SitePageException::invalidTransition('Sayfa ilk kez yayımlandıktan sonra adresi değiştirilemez.');
                }
                $slug = $this->requireFreeExplicitSlug($explicitSlug, $locked->getId());
            }

            $changedFields = [];
            if (null !== $normalizedSeo) {
                $previousSeo = [
                    'seo_title' => $locked->getSeoTitle(),
                    'seo_description' => $locked->getSeoDescription(),
                    'og_title' => $locked->getOgTitle(),
                    'og_description' => $locked->getOgDescription(),
                ];
                foreach (['seo_title', 'seo_description', 'og_title', 'og_description'] as $field) {
                    if (\array_key_exists($field, $normalizedSeo) && $previousSeo[$field] !== $normalizedSeo[$field]) {
                        $changedFields[] = $field;
                    }
                }
            }

            $now = UtcInstant::ensure($this->clock->now());
            $locked->revise($freshActor, $title, $slug, $summary, $body, $now, $normalizedSeo);
            $this->entityManager->flush();

            $idStr = $locked->getId()->toRfc4122();
            $auditMetadata = [
                'resource_type' => 'site_page',
                'resource_id' => $idStr,
                'site_page_id' => $idStr,
                'status' => $locked->getStatus()->value,
                'version' => $locked->getVersion(),
            ];
            if ([] !== $changedFields) {
                // Field names only; the SEO text itself never reaches the audit log.
                $auditMetadata['changed_fields'] = $changedFields;
            }
            $this->recordAudit(SecurityAuditAction::SitePageUpdated, $freshActor, $auditMetadata);
            $this->entityManager->flush();

            return $locked;
        });
    }

    public function publish(
        User $actor,
        Uuid $pageId,
        ?int $expectedVersion = null,
        ?SitePageStatus $expectedStatus = null,
    ): SitePage {
        $actorId = $actor->getId();

        return $this->transactional(function () use ($actorId, $pageId, $expectedVersion, $expectedStatus): SitePage {
            $locked = $this->lockPage($pageId);
            $freshActor = $this->freshActor($actorId);
            $this->assertExpectedState($locked, $expectedVersion, $expectedStatus);

            $oldStatus = $locked->getStatus();
            $now = UtcInstant::ensure($this->clock->now());
            $locked->markPublished($freshActor, $now);
            $this->entityManager->flush();

            $idStr = $locked->getId()->toRfc4122();
            $this->recordAudit(SecurityAuditAction::SitePagePublished, $freshActor, [
                'resource_type' => 'site_page',
                'resource_id' => $idStr,
                'site_page_id' => $idStr,
                'old_status' => $oldStatus->value,
                'status' => $locked->getStatus()->value,
                'version' => $locked->getVersion(),
            ]);
            $this->entityManager->flush();

            return $locked;
        });
    }

    public function unpublish(
        User $actor,
        Uuid $pageId,
        ?int $expectedVersion = null,
        ?SitePageStatus $expectedStatus = null,
    ): SitePage {
        $actorId = $actor->getId();

        return $this->transactional(function () use ($actorId, $pageId, $expectedVersion, $expectedStatus): SitePage {
            $locked = $this->lockPage($pageId);
            $freshActor = $this->freshActor($actorId);
            $this->assertExpectedState($locked, $expectedVersion, $expectedStatus);

            $oldStatus = $locked->getStatus();
            $now = UtcInstant::ensure($this->clock->now());
            $locked->markUnpublished($freshActor, $now);
            $this->entityManager->flush();

            $idStr = $locked->getId()->toRfc4122();
            $this->recordAudit(SecurityAuditAction::SitePageUnpublished, $freshActor, [
                'resource_type' => 'site_page',
                'resource_id' => $idStr,
                'site_page_id' => $idStr,
                'old_status' => $oldStatus->value,
                'status' => $locked->getStatus()->value,
                'reason_code' => 'admin_unpublished',
                'version' => $locked->getVersion(),
            ]);
            $this->entityManager->flush();

            return $locked;
        });
    }

    private function lockPage(Uuid $pageId): SitePage
    {
        $page = $this->entityManager->createQueryBuilder()
            ->select('page')
            ->from(SitePage::class, 'page')
            ->andWhere('page.id = :id')
            ->setParameter('id', $pageId, 'uuid')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
        if (!$page instanceof SitePage) {
            throw SitePageException::notFound();
        }

        return $page;
    }

    private function freshActor(Uuid $actorId): User
    {
        $actor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
        if (!$actor instanceof User || !$this->adminAuthorization->canViewPlannedAdminSections($actor)) {
            throw SitePageException::unauthorized();
        }

        return $actor;
    }

    private function assertExpectedState(SitePage $page, ?int $expectedVersion, ?SitePageStatus $expectedStatus): void
    {
        if (null !== $expectedVersion && $page->getVersion() !== $expectedVersion) {
            throw SitePageException::conflict();
        }
        if (null !== $expectedStatus && $page->getStatus() !== $expectedStatus) {
            throw SitePageException::conflict();
        }
    }

    /**
     * An explicitly typed slug must be free; a taken slug is a form error, never a silent rename.
     */
    private function requireFreeExplicitSlug(string $slug, ?Uuid $exceptPageId = null): string
    {
        $existing = $this->pages->findOneBySlug($slug);
        if ($existing instanceof SitePage && (null === $exceptPageId || !$existing->getId()->equals($exceptPageId))) {
            throw SitePageException::invalidInput('Bu sayfa adresi başka bir sayfada kullanılıyor; farklı bir adres seçin.');
        }

        return $slug;
    }

    /**
     * Title-derived slugs get a deterministic numeric suffix on collision, like Blog.
     */
    private function uniqueGeneratedSlug(string $base): string
    {
        $slug = $base;
        $suffix = 2;
        while ($this->pages->findOneBySlug($slug) instanceof SitePage) {
            if ($suffix > 50) {
                return mb_substr($base, 0, 70, 'UTF-8').'-'.substr(bin2hex(random_bytes(4)), 0, 8);
            }
            $slug = mb_substr($base, 0, 70, 'UTF-8').'-'.$suffix;
            ++$suffix;
        }

        return $slug;
    }

    /**
     * Transaction helper that does not close the EntityManager on domain/conflict failure
     * (unlike {@see EntityManagerInterface::wrapInTransaction}), so callers can safely
     * re-read fresh DB state for 409/422 rendering or run subsequent operations.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function transactional(\Closure $work): mixed
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $result = $work();
            $this->entityManager->flush();
            $connection->commit();

            return $result;
        } catch (SitePageException $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            if ($this->entityManager->isOpen()) {
                $this->entityManager->clear();
            }

            throw $e;
        } catch (UniqueConstraintViolationException|DeadlockException|LockWaitTimeoutException) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            if ($this->entityManager->isOpen()) {
                $this->entityManager->clear();
            }

            throw SitePageException::conflict();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->entityManager->close();

            throw $e;
        }
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function fields(string $title, string $summary, string $body): array
    {
        return [
            SitePageText::plain($title, SitePageText::TITLE_MIN, SitePageText::TITLE_MAX, false, 'Başlık'),
            SitePageText::plain($summary, SitePageText::SUMMARY_MIN, SitePageText::SUMMARY_MAX, false, 'Kısa özet'),
            SitePageText::plain($body, SitePageText::BODY_MIN, SitePageText::BODY_MAX, true, 'Sayfa metni'),
        ];
    }

    private function normalizeCreateToken(?string $createToken): ?string
    {
        if (null === $createToken) {
            return null;
        }
        $trimmed = trim($createToken);
        if ('' === $trimmed) {
            return null;
        }
        if (!Uuid::isValid($trimmed)) {
            throw SitePageException::invalidInput('Form gönderim anahtarı geçersiz.');
        }

        return Uuid::fromString($trimmed)->toRfc4122();
    }

    /**
     * @param array<string, int|string|list<string>> $metadata
     */
    private function recordAudit(SecurityAuditAction $action, User $actor, array $metadata): void
    {
        $this->auditRecorder->record(new SecurityAuditContext(
            action: $action,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: $metadata,
            correlationId: Uuid::v7()->toRfc4122(),
            captureRequestHashes: false,
        ), false);
    }
}
