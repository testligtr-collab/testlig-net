<?php

declare(strict_types=1);

namespace App\Service\SiteCms;

use App\Dto\SecurityAuditContext;
use App\Entity\SiteCmsItem;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\SiteCmsKind;
use App\Exception\SiteCmsException;
use App\Repository\SiteCmsItemRepository;
use App\Security\AdminAuthorization;
use App\Service\FreshUserLoader;
use App\Service\SecurityAuditRecorder;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin writes for FAQ, footer links, and featured cards.
 */
final class SiteCmsManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SiteCmsItemRepository $items,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly FreshUserLoader $freshUsers,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
    ) {
    }

    public function create(Uuid $actorId, SiteCmsKind $kind, string $title, string $body, string $href): SiteCmsItem
    {
        return $this->entityManager->wrapInTransaction(function () use ($actorId, $kind, $title, $body, $href): SiteCmsItem {
            $actor = $this->requireActor($actorId);
            if ($this->items->countKind($kind) >= SiteCmsText::KIND_LIMIT) {
                throw SiteCmsException::invalid('Bu türde en fazla 40 kayıt olabilir.');
            }
            $item = new SiteCmsItem(
                $kind,
                SiteCmsText::title($title),
                SiteCmsText::body($body),
                SiteCmsText::href($kind, $href),
                $this->items->nextPosition($kind),
                $this->clock->now(),
            );
            $this->entityManager->persist($item);
            $this->entityManager->flush();
            $this->audit(SecurityAuditAction::SiteCmsCreated, $actor, $item);

            return $item;
        });
    }

    public function update(Uuid $actorId, Uuid $id, string $title, string $body, string $href): SiteCmsItem
    {
        return $this->entityManager->wrapInTransaction(function () use ($actorId, $id, $title, $body, $href): SiteCmsItem {
            $actor = $this->requireActor($actorId);
            $item = $this->requireItem($id);
            $item->rewrite(
                SiteCmsText::title($title),
                SiteCmsText::body($body),
                SiteCmsText::href($item->getKind(), $href),
                $this->clock->now(),
            );
            $this->entityManager->flush();
            $this->audit(SecurityAuditAction::SiteCmsUpdated, $actor, $item);

            return $item;
        });
    }

    public function publish(Uuid $actorId, Uuid $id): SiteCmsItem
    {
        return $this->entityManager->wrapInTransaction(function () use ($actorId, $id): SiteCmsItem {
            $actor = $this->requireActor($actorId);
            $item = $this->requireItem($id);
            $item->publish($this->clock->now());
            $this->entityManager->flush();
            $this->audit(SecurityAuditAction::SiteCmsPublished, $actor, $item);

            return $item;
        });
    }

    public function unpublish(Uuid $actorId, Uuid $id): SiteCmsItem
    {
        return $this->entityManager->wrapInTransaction(function () use ($actorId, $id): SiteCmsItem {
            $actor = $this->requireActor($actorId);
            $item = $this->requireItem($id);
            $item->unpublish($this->clock->now());
            $this->entityManager->flush();
            $this->audit(SecurityAuditAction::SiteCmsUnpublished, $actor, $item);

            return $item;
        });
    }

    public function move(Uuid $actorId, Uuid $id, string $direction): void
    {
        $this->entityManager->wrapInTransaction(function () use ($actorId, $id, $direction): void {
            $actor = $this->requireActor($actorId);
            $item = $this->requireItem($id);
            $rows = $this->items->listAdmin($item->getKind());
            $index = null;
            foreach ($rows as $i => $row) {
                if ($row->getId()->equals($item->getId())) {
                    $index = $i;
                    break;
                }
            }
            if (null === $index) {
                throw SiteCmsException::notFound();
            }
            $swap = 'yukari' === $direction ? $index - 1 : ('asagi' === $direction ? $index + 1 : null);
            if (null === $swap || !isset($rows[$swap])) {
                return;
            }
            $now = $this->clock->now();
            $other = $rows[$swap];
            $current = $item->getPosition();
            $item->moveTo($other->getPosition(), $now);
            $other->moveTo($current, $now);
            $this->entityManager->flush();
            $this->audit(SecurityAuditAction::SiteCmsUpdated, $actor, $item);
        });
    }

    private function requireActor(Uuid $actorId): User
    {
        $actor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
        if (!$actor instanceof User || !$this->adminAuthorization->canViewPlannedAdminSections($actor)) {
            throw SiteCmsException::invalid('Bu işlem için yetkiniz yok.');
        }

        return $actor;
    }

    private function requireItem(Uuid $id): SiteCmsItem
    {
        $item = $this->items->find($id);
        if (!$item instanceof SiteCmsItem) {
            throw SiteCmsException::notFound();
        }

        return $item;
    }

    private function audit(SecurityAuditAction $action, User $actor, SiteCmsItem $item): void
    {
        $this->auditRecorder->record(new SecurityAuditContext(
            action: $action,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'site_cms_item_id' => $item->getId()->toRfc4122(),
                'site_cms_kind' => $item->getKind()->value,
                'status' => $item->getStatus()->value,
            ],
            correlationId: Uuid::v7()->toRfc4122(),
            captureRequestHashes: false,
        ), true);
    }
}
