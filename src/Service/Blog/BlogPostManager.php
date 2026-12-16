<?php

declare(strict_types=1);

namespace App\Service\Blog;

use App\Dto\SecurityAuditContext;
use App\Entity\BlogCategory;
use App\Entity\BlogPost;
use App\Entity\User;
use App\Enum\BlogPostStatus;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Exception\BlogPostException;
use App\Repository\BlogCategoryRepository;
use App\Repository\BlogPostRepository;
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
 * Manages Blog categories and editorial lifecycle under the existing News admin permission
 * (`AdminAuthorization::canManageNews`) with strict separation of duties and immutable slugs.
 */
final class BlogPostManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BlogPostRepository $posts,
        private readonly BlogCategoryRepository $categories,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly FreshUserLoader $freshUsers,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
    ) {
    }

    public function createCategory(User $actor, string $name): BlogCategory
    {
        $actorId = $actor->getId();
        $name = BlogText::plain($name, BlogText::CATEGORY_MIN, BlogText::CATEGORY_MAX, false, 'Kategori adı');

        return $this->transactional(function () use ($actorId, $name): BlogCategory {
            $freshActor = $this->freshActor($actorId);
            $now = UtcInstant::ensure($this->clock->now());
            $category = BlogCategory::create(
                $name,
                $this->uniqueCategorySlug(BlogText::slug($name, 'kategori')),
                $freshActor,
                $now,
            );
            $this->entityManager->persist($category);
            $this->entityManager->flush();

            $categoryId = $category->getId()->toRfc4122();
            $this->recordAudit(SecurityAuditAction::BlogCategoryCreated, $freshActor, [
                'resource_type' => 'blog_category',
                'resource_id' => $categoryId,
                'blog_category_id' => $categoryId,
            ]);
            $this->entityManager->flush();

            return $category;
        });
    }

    public function createDraft(
        User $actor,
        string $title,
        string $summary,
        string $body,
        ?Uuid $categoryId,
        ?string $createToken = null,
    ): BlogPost {
        $actorId = $actor->getId();
        [$title, $summary, $body] = $this->fields($title, $summary, $body);
        $normalizedToken = $this->normalizeCreateToken($createToken);

        return $this->transactional(function () use ($actorId, $title, $summary, $body, $categoryId, $normalizedToken): BlogPost {
            $freshActor = $this->freshActor($actorId);
            if (null !== $normalizedToken && $this->posts->findOneByCreateToken($normalizedToken) instanceof BlogPost) {
                throw BlogPostException::duplicateSubmission();
            }

            $category = $this->optionalCategory($categoryId);
            $now = UtcInstant::ensure($this->clock->now());
            $post = BlogPost::createDraft(
                $freshActor,
                $title,
                $this->uniquePostSlug(BlogText::slug($title, 'yazi')),
                $summary,
                $body,
                $category,
                $now,
                $normalizedToken,
            );
            $this->entityManager->persist($post);
            $this->entityManager->flush();

            $postId = $post->getId()->toRfc4122();
            $metadata = [
                'resource_type' => 'blog_post',
                'resource_id' => $postId,
                'blog_post_id' => $postId,
                'status' => $post->getStatus()->value,
                'version' => $post->getVersion(),
            ];
            if ($category instanceof BlogCategory) {
                $metadata['blog_category_id'] = $category->getId()->toRfc4122();
            }
            $this->recordAudit(SecurityAuditAction::BlogPostCreated, $freshActor, $metadata);
            $this->entityManager->flush();

            return $post;
        });
    }

    public function updateEditorial(
        User $actor,
        Uuid $postId,
        string $title,
        string $summary,
        string $body,
        ?Uuid $categoryId,
        ?int $expectedVersion = null,
        ?BlogPostStatus $expectedStatus = null,
    ): BlogPost {
        $actorId = $actor->getId();
        [$title, $summary, $body] = $this->fields($title, $summary, $body);

        return $this->transactional(function () use (
            $actorId,
            $postId,
            $title,
            $summary,
            $body,
            $categoryId,
            $expectedVersion,
            $expectedStatus,
        ): BlogPost {
            $locked = $this->lockPost($postId);
            $freshActor = $this->freshActor($actorId);
            $this->assertExpectedState($locked, $expectedVersion, $expectedStatus);

            $category = $this->optionalCategory($categoryId);
            $now = UtcInstant::ensure($this->clock->now());
            $locked->reviseEditorial($freshActor, $title, $summary, $body, $category, $now);
            $this->entityManager->flush();

            $idStr = $locked->getId()->toRfc4122();
            $metadata = [
                'resource_type' => 'blog_post',
                'resource_id' => $idStr,
                'blog_post_id' => $idStr,
                'status' => $locked->getStatus()->value,
                'version' => $locked->getVersion(),
            ];
            if ($category instanceof BlogCategory) {
                $metadata['blog_category_id'] = $category->getId()->toRfc4122();
            }
            $this->recordAudit(SecurityAuditAction::BlogPostUpdated, $freshActor, $metadata);
            $this->entityManager->flush();

            return $locked;
        });
    }

    public function publish(
        User $actor,
        Uuid $postId,
        ?int $expectedVersion = null,
        ?BlogPostStatus $expectedStatus = null,
    ): BlogPost {
        $actorId = $actor->getId();

        return $this->transactional(function () use ($actorId, $postId, $expectedVersion, $expectedStatus): BlogPost {
            $locked = $this->lockPost($postId);
            $freshActor = $this->freshActor($actorId);
            $this->assertExpectedState($locked, $expectedVersion, $expectedStatus);

            $oldStatus = $locked->getStatus();
            $now = UtcInstant::ensure($this->clock->now());
            $locked->markPublished($freshActor, $now);
            $this->entityManager->flush();

            $idStr = $locked->getId()->toRfc4122();
            $metadata = [
                'resource_type' => 'blog_post',
                'resource_id' => $idStr,
                'blog_post_id' => $idStr,
                'old_status' => $oldStatus->value,
                'status' => $locked->getStatus()->value,
                'version' => $locked->getVersion(),
            ];
            $category = $locked->getCategory();
            if ($category instanceof BlogCategory) {
                $metadata['blog_category_id'] = $category->getId()->toRfc4122();
            }
            $this->recordAudit(SecurityAuditAction::BlogPostPublished, $freshActor, $metadata);
            $this->entityManager->flush();

            return $locked;
        });
    }

    public function unpublish(
        User $actor,
        Uuid $postId,
        ?int $expectedVersion = null,
        ?BlogPostStatus $expectedStatus = null,
    ): BlogPost {
        $actorId = $actor->getId();

        return $this->transactional(function () use ($actorId, $postId, $expectedVersion, $expectedStatus): BlogPost {
            $locked = $this->lockPost($postId);
            $freshActor = $this->freshActor($actorId);
            $this->assertExpectedState($locked, $expectedVersion, $expectedStatus);

            $oldStatus = $locked->getStatus();
            $now = UtcInstant::ensure($this->clock->now());
            $locked->markUnpublished($freshActor, $now);
            $this->entityManager->flush();

            $idStr = $locked->getId()->toRfc4122();
            $metadata = [
                'resource_type' => 'blog_post',
                'resource_id' => $idStr,
                'blog_post_id' => $idStr,
                'old_status' => $oldStatus->value,
                'status' => $locked->getStatus()->value,
                'reason_code' => 'admin_unpublished',
                'version' => $locked->getVersion(),
            ];
            $category = $locked->getCategory();
            if ($category instanceof BlogCategory) {
                $metadata['blog_category_id'] = $category->getId()->toRfc4122();
            }
            $this->recordAudit(SecurityAuditAction::BlogPostUnpublished, $freshActor, $metadata);
            $this->entityManager->flush();

            return $locked;
        });
    }

    private function lockPost(Uuid $postId): BlogPost
    {
        $post = $this->entityManager->createQueryBuilder()
            ->select('post')
            ->from(BlogPost::class, 'post')
            ->andWhere('post.id = :id')
            ->setParameter('id', $postId, 'uuid')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
        if (!$post instanceof BlogPost) {
            throw BlogPostException::notFound();
        }

        return $post;
    }

    private function freshActor(Uuid $actorId): User
    {
        $actor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
        if (!$actor instanceof User || !$this->adminAuthorization->canManageNews($actor)) {
            throw BlogPostException::unauthorized();
        }

        return $actor;
    }

    private function assertExpectedState(BlogPost $post, ?int $expectedVersion, ?BlogPostStatus $expectedStatus): void
    {
        if (null !== $expectedVersion && $post->getVersion() !== $expectedVersion) {
            throw BlogPostException::conflict();
        }
        if (null !== $expectedStatus && $post->getStatus() !== $expectedStatus) {
            throw BlogPostException::conflict();
        }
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
        } catch (BlogPostException $e) {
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

            throw BlogPostException::conflict();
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
            BlogText::plain($title, BlogText::TITLE_MIN, BlogText::TITLE_MAX, false, 'Başlık'),
            BlogText::plain($summary, BlogText::SUMMARY_MIN, BlogText::SUMMARY_MAX, false, 'Kısa özet'),
            BlogText::plain($body, BlogText::BODY_MIN, BlogText::BODY_MAX, true, 'Yazı metni'),
        ];
    }

    private function optionalCategory(?Uuid $categoryId): ?BlogCategory
    {
        if (!$categoryId instanceof Uuid) {
            return null;
        }
        $category = $this->categories->findOneById($categoryId);
        if (!$category instanceof BlogCategory) {
            throw BlogPostException::invalidInput('Seçilen blog kategorisi bulunamadı.');
        }

        return $category;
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
            throw BlogPostException::invalidInput('Form gönderim anahtarı geçersiz.');
        }

        return Uuid::fromString($trimmed)->toRfc4122();
    }

    private function uniqueCategorySlug(string $base): string
    {
        return $this->uniqueSlug($base, fn (string $slug): bool => $this->categories->findOneBySlug($slug) instanceof BlogCategory);
    }

    private function uniquePostSlug(string $base): string
    {
        return $this->uniqueSlug($base, fn (string $slug): bool => $this->posts->findOneBySlug($slug) instanceof BlogPost);
    }

    /**
     * @param callable(string): bool $taken
     */
    private function uniqueSlug(string $base, callable $taken): string
    {
        $slug = $base;
        $suffix = 2;
        while ($taken($slug)) {
            if ($suffix > 50) {
                $short = substr(bin2hex(random_bytes(4)), 0, 8);

                return mb_substr($base, 0, 70, 'UTF-8').'-'.$short;
            }
            $slug = mb_substr($base, 0, 70, 'UTF-8').'-'.$suffix;
            ++$suffix;
        }

        return $slug;
    }

    /**
     * @param array<string, int|string> $metadata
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
