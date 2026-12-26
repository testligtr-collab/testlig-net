<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\SecurityAuditContext;
use App\Entity\CatalogTopic;
use App\Entity\User;
use App\Entity\VideoLibraryItem;
use App\Enum\CatalogPublicationStatus;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\VideoLibraryStatus;
use App\Exception\LearningContentException;
use App\Exception\VideoLibraryException;
use App\LearningContent\Document\VideoUrlParser;
use App\Repository\CatalogTopicRepository;
use App\Repository\VideoLibraryItemRepository;
use App\Security\AdminAuthorization;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin writes for the independent YouTube/Vimeo catalog.
 */
final class VideoLibraryManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly VideoLibraryItemRepository $items,
        private readonly CatalogTopicRepository $topics,
        private readonly VideoUrlParser $videoUrls,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly FreshUserLoader $freshUsers,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
    ) {
    }

    public function create(Uuid $actorId, string $title, string $description, string $url, string $topicId): VideoLibraryItem
    {
        return $this->entityManager->wrapInTransaction(function () use ($actorId, $title, $description, $url, $topicId): VideoLibraryItem {
            $actor = $this->requireActor($actorId);
            $item = new VideoLibraryItem(
                $this->title($title),
                $this->description($description),
                $this->embed($url),
                $this->requirePublishedTopic($topicId),
                $actor,
                $this->clock->now(),
            );
            $this->entityManager->persist($item);
            $this->entityManager->flush();
            $this->audit(SecurityAuditAction::VideoLibraryCreated, $actor, $item);

            return $item;
        });
    }

    public function publish(Uuid $actorId, Uuid $id): VideoLibraryItem
    {
        return $this->entityManager->wrapInTransaction(function () use ($actorId, $id): VideoLibraryItem {
            $actor = $this->requireActor($actorId);
            $item = $this->requireItem($id);
            $this->assertTopicVisible($item->getTopic());
            $item->publish($actor, $this->clock->now());
            $this->entityManager->flush();
            $this->audit(SecurityAuditAction::VideoLibraryPublished, $actor, $item);

            return $item;
        });
    }

    public function unpublish(Uuid $actorId, Uuid $id): VideoLibraryItem
    {
        return $this->entityManager->wrapInTransaction(function () use ($actorId, $id): VideoLibraryItem {
            $actor = $this->requireActor($actorId);
            $item = $this->requireItem($id);
            if (VideoLibraryStatus::Published !== $item->getStatus()) {
                throw VideoLibraryException::invalid('Yalnız yayındaki kayıt yayından kaldırılır.');
            }
            $item->unpublish($this->clock->now());
            $this->entityManager->flush();
            $this->audit(SecurityAuditAction::VideoLibraryUnpublished, $actor, $item);

            return $item;
        });
    }

    private function requireActor(Uuid $actorId): User
    {
        $actor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
        if (!$actor instanceof User || !$this->adminAuthorization->canViewPlannedAdminSections($actor)) {
            throw VideoLibraryException::invalid('Bu işlem için yetkiniz yok.');
        }

        return $actor;
    }

    private function requireItem(Uuid $id): VideoLibraryItem
    {
        $item = $this->items->findOneById($id);
        if (!$item instanceof VideoLibraryItem) {
            throw VideoLibraryException::notFound();
        }

        return $item;
    }

    private function requirePublishedTopic(string $topicId): CatalogTopic
    {
        if (!Uuid::isValid($topicId)) {
            throw VideoLibraryException::invalid('Yayımlanmış bir konu seçilmeli.');
        }
        $topic = $this->topics->findOneById(Uuid::fromString($topicId));
        if (!$topic instanceof CatalogTopic) {
            throw VideoLibraryException::invalid('Yayımlanmış bir konu seçilmeli.');
        }
        $this->assertTopicVisible($topic);

        return $topic;
    }

    private function assertTopicVisible(CatalogTopic $topic): void
    {
        $unit = $topic->getUnit();
        $subject = $unit->getSubject();
        if (
            CatalogPublicationStatus::Published !== $topic->getStatus()
            || CatalogPublicationStatus::Published !== $unit->getStatus()
            || CatalogPublicationStatus::Published !== $subject->getStatus()
        ) {
            throw VideoLibraryException::invalid('Video yalnız yayımlanmış katalog konusuna bağlanır.');
        }
    }

    private function title(string $title): string
    {
        $title = trim($title);
        $length = mb_strlen($title);
        if ($length < VideoLibraryItem::TITLE_MIN || $length > VideoLibraryItem::TITLE_MAX) {
            throw VideoLibraryException::invalid('Başlık 2 ile 180 karakter arasında olmalı.');
        }

        return $title;
    }

    private function description(string $description): string
    {
        $description = trim($description);
        if (mb_strlen($description) > VideoLibraryItem::DESCRIPTION_MAX) {
            throw VideoLibraryException::invalid('Açıklama en fazla 500 karakter olabilir.');
        }

        return $description;
    }

    private function embed(string $url): \App\LearningContent\Document\VideoEmbed
    {
        try {
            return $this->videoUrls->parse($url);
        } catch (LearningContentException) {
            throw VideoLibraryException::invalid(VideoUrlParser::MESSAGE);
        }
    }

    private function audit(SecurityAuditAction $action, User $actor, VideoLibraryItem $item): void
    {
        $this->auditRecorder->record(new SecurityAuditContext(
            action: $action,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'video_library_item_id' => $item->getId()->toRfc4122(),
                'status' => $item->getStatus()->value,
            ],
            correlationId: Uuid::v7()->toRfc4122(),
            captureRequestHashes: false,
        ), true);
    }
}
