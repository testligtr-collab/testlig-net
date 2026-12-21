<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\CommerceFulfillment;
use App\Entity\CommerceOrderItem;
use App\Entity\PaymentAttempt;
use App\Entity\PaymentReconciliationItem;
use App\Entity\PaymentWebhookInboxEvent;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Read-only related records shown on the admin payment detail page.
 * Called only after the existing authorized payment detail lookup succeeds.
 */
final class AdminPaymentDetailPresentationQuery
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @return array{
     *     packages: list<string>,
     *     order_id: ?string,
     *     buyer_kind: ?string,
     *     webhooks: list<array{id: string, event_type: string, status: string, received_at: \DateTimeImmutable}>,
     *     licenses: list<array{id: string, status: string, fulfilled_at: ?\DateTimeImmutable, valid_until: \DateTimeImmutable, created_at: \DateTimeImmutable}>,
     *     reconciliations: list<array{run_id: string, outcome: string, checked_at: \DateTimeImmutable}>
     * }
     */
    public function forAttempt(Uuid $attemptId): array
    {
        $empty = [
            'packages' => [],
            'order_id' => null,
            'buyer_kind' => null,
            'webhooks' => [],
            'licenses' => [],
            'reconciliations' => [],
        ];

        $attempt = $this->em->find(PaymentAttempt::class, $attemptId);
        if (!$attempt instanceof PaymentAttempt) {
            return $empty;
        }

        $order = $attempt->getOrder();
        $packages = [];
        /** @var list<CommerceOrderItem> $items */
        $items = $this->em->createQueryBuilder()
            ->select('i', 'p')
            ->from(CommerceOrderItem::class, 'i')
            ->join('i.package', 'p')
            ->andWhere('i.order = :order')
            ->setParameter('order', $order->getId())
            ->getQuery()
            ->getResult();
        foreach ($items as $item) {
            $packages[] = $item->getPackage()->getName();
        }

        $buyerKind = null;
        if (null !== $order->getUser()) {
            $buyerKind = 'Kullanıcı';
        } elseif (null !== $order->getInstitution()) {
            $buyerKind = $order->getInstitution()->getName();
        }

        $webhooks = [];
        /** @var list<PaymentWebhookInboxEvent> $events */
        $events = $this->em->createQueryBuilder()
            ->select('e')
            ->from(PaymentWebhookInboxEvent::class, 'e')
            ->andWhere('e.paymentAttempt = :attempt')
            ->setParameter('attempt', $attemptId)
            ->orderBy('e.receivedAt', 'ASC')
            ->getQuery()
            ->getResult();
        foreach ($events as $event) {
            $webhooks[] = [
                'id' => $event->getId()->toRfc4122(),
                'event_type' => $event->getEventType()->value,
                'status' => $event->getProcessingStatus()->value,
                'received_at' => $event->getReceivedAt(),
            ];
        }

        $licenses = [];
        /** @var list<CommerceFulfillment> $fulfillments */
        $fulfillments = $this->em->createQueryBuilder()
            ->select('f', 'l')
            ->from(CommerceFulfillment::class, 'f')
            ->leftJoin('f.accessLicense', 'l')
            ->andWhere('f.paymentAttempt = :attempt')
            ->setParameter('attempt', $attemptId)
            ->orderBy('f.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
        foreach ($fulfillments as $fulfillment) {
            $license = $fulfillment->getAccessLicense();
            if (null === $license) {
                continue;
            }
            $licenses[] = [
                'id' => $license->getId()->toRfc4122(),
                'status' => $fulfillment->getStatus()->value,
                'fulfilled_at' => $fulfillment->getFulfilledAt(),
                'valid_until' => $license->getValidUntil(),
                'created_at' => $license->getCreatedAt(),
            ];
        }

        $reconciliations = [];
        /** @var list<PaymentReconciliationItem> $reconItems */
        $reconItems = $this->em->createQueryBuilder()
            ->select('r', 'run')
            ->from(PaymentReconciliationItem::class, 'r')
            ->join('r.run', 'run')
            ->andWhere('r.paymentAttempt = :attempt')
            ->setParameter('attempt', $attemptId)
            ->orderBy('r.checkedAt', 'DESC')
            ->setMaxResults(5)
            ->getQuery()
            ->getResult();
        foreach ($reconItems as $reconItem) {
            $reconciliations[] = [
                'run_id' => $reconItem->getRun()->getId()->toRfc4122(),
                'outcome' => $reconItem->getOutcome()->value,
                'checked_at' => $reconItem->getCheckedAt(),
            ];
        }

        return [
            'packages' => array_values(array_unique($packages)),
            'order_id' => $order->getId()->toRfc4122(),
            'buyer_kind' => $buyerKind,
            'webhooks' => $webhooks,
            'licenses' => $licenses,
            'reconciliations' => $reconciliations,
        ];
    }
}
