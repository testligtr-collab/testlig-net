<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Dto\AdminPagedResult;
use App\Entity\AccessLicense;
use App\Entity\AccessPackage;
use App\Entity\AccessPackageAssessmentGrant;
use App\Entity\AccessPackageCatalogGrant;
use App\Entity\AccessPackageLearningContentGrant;
use App\Entity\AccessPackageVersion;
use App\Entity\CommerceFulfillment;
use App\Entity\CommerceOrder;
use App\Entity\CommerceOrderItem;
use App\Entity\CommerceSubscription;
use App\Entity\CommercialOffer;
use App\Entity\InstitutionLicenseSeat;
use App\Entity\PaymentAttempt;
use App\Enum\AccessLicenseStatus;
use App\Enum\AccessPackageStatus;
use App\Enum\AccessPackageVersionStatus;
use App\Enum\CommerceOrderStatus;
use App\Enum\CommerceSubscriptionStatus;
use App\Enum\CommercialOfferStatus;
use App\Enum\InstitutionLicenseSeatStatus;
use App\Exception\CommerceException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Read-only commerce catalog/order/license projections for Admin + SuperAdmin.
 */
final class AdminCommerceCatalogQuery
{
    public function __construct(
        private readonly AdminActorGuard $actorGuard,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @param array<string, mixed> $rawFilters
     *
     * @return AdminPagedResult<array<string, mixed>>
     */
    public function listPackages(Uuid $actorId, array $rawFilters = []): AdminPagedResult
    {
        $this->actorGuard->requireCommerceView($actorId);
        $filters = $this->pick($rawFilters, ['status', 'q', 'page', 'page_size']);
        $page = AdminPagination::normalizePage((int) ($filters['page'] ?? 1));
        $pageSize = AdminPagination::normalizePageSize((int) ($filters['page_size'] ?? AdminPagination::DEFAULT_PAGE_SIZE));

        $qb = $this->em->createQueryBuilder()->select('p')->from(AccessPackage::class, 'p');
        if (isset($filters['status']) && \is_string($filters['status']) && '' !== $filters['status']) {
            $status = AccessPackageStatus::tryFrom($filters['status']);
            if (!$status instanceof AccessPackageStatus) {
                throw CommerceException::invalidInput('Invalid package status filter.');
            }
            $qb->andWhere('p.status = :status')->setParameter('status', $status);
        }
        if (isset($filters['q']) && \is_string($filters['q']) && '' !== trim($filters['q'])) {
            $q = '%'.mb_strtolower(trim($filters['q'])).'%';
            $qb->andWhere('LOWER(p.code) LIKE :q OR LOWER(p.name) LIKE :q OR LOWER(p.normalizedName) LIKE :q')
                ->setParameter('q', $q);
        }
        $total = (int) (clone $qb)->select('COUNT(p.id)')->getQuery()->getSingleScalarResult();
        /** @var list<AccessPackage> $rows */
        $rows = $qb->orderBy('p.updatedAt', 'DESC')->addOrderBy('p.id', 'DESC')
            ->setFirstResult(AdminPagination::offset($page, $pageSize))->setMaxResults($pageSize)
            ->getQuery()->getResult();

        $packageIds = array_map(static fn (AccessPackage $p): Uuid => $p->getId(), $rows);
        $activeByPackage = $this->activeVersionsByPackageIds($packageIds);
        $versionIds = [];
        foreach ($activeByPackage as $version) {
            $versionIds[] = $version->getId();
        }
        $catalogCounts = $this->grantCountsByVersionIds(AccessPackageCatalogGrant::class, $versionIds);
        $assessmentCounts = $this->grantCountsByVersionIds(AccessPackageAssessmentGrant::class, $versionIds);
        $contentCounts = $this->grantCountsByVersionIds(AccessPackageLearningContentGrant::class, $versionIds);

        $offersByPackage = [];
        $subscribersByPackage = [];
        if ([] !== $packageIds) {
            /** @var list<CommercialOffer> $offers */
            $offers = $this->em->createQueryBuilder()
                ->select('o')
                ->from(CommercialOffer::class, 'o')
                ->andWhere('o.package IN (:packageIds)')
                ->setParameter('packageIds', $packageIds)
                ->orderBy('o.priceAmountMinor', 'ASC')
                ->getQuery()
                ->getResult();
            foreach ($offers as $offer) {
                $offersByPackage[$offer->getPackage()->getId()->toRfc4122()][] = [
                    'name' => $offer->getName(),
                    'status' => $offer->getStatus()->value,
                    'price_amount_minor' => $offer->getPriceAmountMinor(),
                    'currency' => $offer->getCurrency(),
                    'billing_interval' => $offer->getBillingInterval()?->value,
                    'billing_type' => $offer->getBillingType()->value,
                ];
            }

            /** @var list<array{packageId: mixed, total: mixed}> $subscriberRows */
            $subscriberRows = $this->em->createQueryBuilder()
                ->select('IDENTITY(s.package) AS packageId', 'COUNT(s.id) AS total')
                ->from(CommerceSubscription::class, 's')
                ->andWhere('s.package IN (:packageIds)')
                ->andWhere('s.status = :active')
                ->setParameter('packageIds', $packageIds)
                ->setParameter('active', CommerceSubscriptionStatus::Active->value)
                ->groupBy('s.package')
                ->getQuery()
                ->getArrayResult();
            foreach ($subscriberRows as $subscriberRow) {
                $packageId = $subscriberRow['packageId'];
                if ($packageId instanceof Uuid) {
                    $packageId = $packageId->toRfc4122();
                } elseif (\is_string($packageId) && 16 === \strlen($packageId)) {
                    $packageId = Uuid::fromBinary($packageId)->toRfc4122();
                }
                $subscribersByPackage[(string) $packageId] = (int) $subscriberRow['total'];
            }
        }

        /** @var list<array<string, mixed>> $items */
        $items = [];
        foreach ($rows as $package) {
            $packageKey = $package->getId()->toRfc4122();
            $activeVersion = $activeByPackage[$packageKey] ?? null;
            $versionKey = $activeVersion?->getId()->toRfc4122();
            $packageOffers = $offersByPackage[$packageKey] ?? [];
            $activeOffers = array_values(array_filter($packageOffers, static fn (array $offer): bool => 'active' === $offer['status']));
            $items[] = [
                'id' => $packageKey,
                'code' => $package->getCode(),
                'name' => $package->getName(),
                'description' => $package->getDescription(),
                'offers' => [] !== $activeOffers ? $activeOffers : $packageOffers,
                'active_subscriber_count' => $subscribersByPackage[$packageKey] ?? 0,
                'target_type' => $package->getTargetType()->value,
                'status' => $package->getStatus()->value,
                'active_version_number' => $activeVersion?->getVersionNumber(),
                'catalog_grant_count' => null === $versionKey ? 0 : ($catalogCounts[$versionKey] ?? 0),
                'assessment_grant_count' => null === $versionKey ? 0 : ($assessmentCounts[$versionKey] ?? 0),
                'content_grant_count' => null === $versionKey ? 0 : ($contentCounts[$versionKey] ?? 0),
            ];
        }

        return new AdminPagedResult($items, $page, $pageSize, $total);
    }

    /**
     * Package counts per status in a single grouped query (independent from list filters and paging).
     *
     * @return array{total: int, draft: int, active: int, retired: int}
     */
    public function packageStatusCounts(Uuid $actorId): array
    {
        $this->actorGuard->requireCommerceView($actorId);

        /** @var list<array{status: AccessPackageStatus|string, total: int|string}> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('p.status AS status', 'COUNT(p.id) AS total')
            ->from(AccessPackage::class, 'p')
            ->groupBy('p.status')
            ->getQuery()->getArrayResult();

        $counts = ['total' => 0, 'draft' => 0, 'active' => 0, 'retired' => 0];
        foreach ($rows as $row) {
            $status = $row['status'] instanceof AccessPackageStatus ? $row['status'] : AccessPackageStatus::tryFrom((string) $row['status']);
            if (!$status instanceof AccessPackageStatus) {
                continue;
            }
            $counts[$status->value] = (int) $row['total'];
            $counts['total'] += (int) $row['total'];
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPackageDetail(Uuid $actorId, Uuid $packageId): array
    {
        $this->actorGuard->requireCommerceView($actorId);
        $package = $this->em->find(AccessPackage::class, $packageId);
        if (!$package instanceof AccessPackage) {
            throw CommerceException::notFound();
        }

        /** @var list<AccessPackageVersion> $versions */
        $versions = $this->em->createQueryBuilder()
            ->select('v')->from(AccessPackageVersion::class, 'v')
            ->andWhere('v.package = :package')->setParameter('package', $package->getId(), 'uuid')
            ->orderBy('v.versionNumber', 'DESC')->getQuery()->getResult();

        $versionIds = array_map(static fn (AccessPackageVersion $v): Uuid => $v->getId(), $versions);
        $catalogCounts = $this->grantCountsByVersionIds(AccessPackageCatalogGrant::class, $versionIds);
        $assessmentCounts = $this->grantCountsByVersionIds(AccessPackageAssessmentGrant::class, $versionIds);
        $contentCounts = $this->grantCountsByVersionIds(AccessPackageLearningContentGrant::class, $versionIds);

        $versionRows = [];
        foreach ($versions as $version) {
            $versionKey = $version->getId()->toRfc4122();
            $versionRows[] = [
                'id' => $versionKey,
                'version_number' => $version->getVersionNumber(),
                'status' => $version->getStatus()->value,
                'catalog_grant_count' => $catalogCounts[$versionKey] ?? 0,
                'assessment_grant_count' => $assessmentCounts[$versionKey] ?? 0,
                'content_grant_count' => $contentCounts[$versionKey] ?? 0,
            ];
        }

        /** @var list<CommercialOffer> $offers */
        $offers = $this->em->createQueryBuilder()
            ->select('o', 'pv')->from(CommercialOffer::class, 'o')
            ->innerJoin('o.packageVersion', 'pv')
            ->andWhere('o.package = :package')->setParameter('package', $package->getId(), 'uuid')
            ->orderBy('o.updatedAt', 'DESC')->getQuery()->getResult();

        $offerRows = [];
        foreach ($offers as $offer) {
            $offerRows[] = [
                'id' => $offer->getId()->toRfc4122(),
                'code' => $offer->getCode(),
                'name' => $offer->getName(),
                'status' => $offer->getStatus()->value,
                'version_number' => $offer->getPackageVersion()->getVersionNumber(),
                'price_amount_minor' => $offer->getPriceAmountMinor(),
                'currency' => $offer->getCurrency(),
            ];
        }

        return [
            'id' => $package->getId()->toRfc4122(),
            'code' => $package->getCode(),
            'name' => $package->getName(),
            'description' => $package->getDescription(),
            'target_type' => $package->getTargetType()->value,
            'status' => $package->getStatus()->value,
            'default_validity_days' => $package->getDefaultValidityDays(),
            'default_seat_limit' => $package->getDefaultSeatLimit(),
            'created_at' => $package->getCreatedAt(),
            'updated_at' => $package->getUpdatedAt(),
            'versions' => $versionRows,
            'offers' => $offerRows,
        ];
    }

    /**
     * @param array<string, mixed> $rawFilters
     *
     * @return AdminPagedResult<array<string, mixed>>
     */
    public function listOffers(Uuid $actorId, array $rawFilters = []): AdminPagedResult
    {
        $this->actorGuard->requireCommerceView($actorId);
        $filters = $this->pick($rawFilters, ['status', 'q', 'page', 'page_size']);
        $page = AdminPagination::normalizePage((int) ($filters['page'] ?? 1));
        $pageSize = AdminPagination::normalizePageSize((int) ($filters['page_size'] ?? AdminPagination::DEFAULT_PAGE_SIZE));

        $qb = $this->em->createQueryBuilder()
            ->select('o', 'p', 'pv')
            ->from(CommercialOffer::class, 'o')
            ->innerJoin('o.package', 'p')
            ->innerJoin('o.packageVersion', 'pv');
        $status = null;
        if (isset($filters['status']) && \is_string($filters['status']) && '' !== $filters['status']) {
            $status = CommercialOfferStatus::tryFrom($filters['status']);
            if (!$status instanceof CommercialOfferStatus) {
                throw CommerceException::invalidInput('Invalid offer status filter.');
            }
            $qb->andWhere('o.status = :status')->setParameter('status', $status);
        }
        if (isset($filters['q']) && \is_string($filters['q']) && '' !== trim($filters['q'])) {
            $q = '%'.mb_strtolower(trim($filters['q'])).'%';
            $qb->andWhere('LOWER(o.code) LIKE :q OR LOWER(o.name) LIKE :q OR LOWER(p.code) LIKE :q OR LOWER(p.name) LIKE :q')
                ->setParameter('q', $q);
        }
        $countQb = $this->em->createQueryBuilder()->select('COUNT(o.id)')->from(CommercialOffer::class, 'o')
            ->innerJoin('o.package', 'p');
        if ($status instanceof CommercialOfferStatus) {
            $countQb->andWhere('o.status = :status')->setParameter('status', $status);
        }
        if (isset($filters['q']) && \is_string($filters['q']) && '' !== trim($filters['q'])) {
            $q = '%'.mb_strtolower(trim($filters['q'])).'%';
            $countQb->andWhere('LOWER(o.code) LIKE :q OR LOWER(o.name) LIKE :q OR LOWER(p.code) LIKE :q OR LOWER(p.name) LIKE :q')
                ->setParameter('q', $q);
        }
        $total = (int) $countQb->getQuery()->getSingleScalarResult();

        /** @var list<CommercialOffer> $rows */
        $rows = $qb->orderBy('o.updatedAt', 'DESC')->addOrderBy('o.id', 'DESC')
            ->setFirstResult(AdminPagination::offset($page, $pageSize))->setMaxResults($pageSize)
            ->getQuery()->getResult();

        /** @var list<array<string, mixed>> $items */
        $items = [];
        foreach ($rows as $offer) {
            $items[] = [
                'id' => $offer->getId()->toRfc4122(),
                'code' => $offer->getCode(),
                'name' => $offer->getName(),
                'package_code' => $offer->getPackage()->getCode(),
                'package_name' => $offer->getPackage()->getName(),
                'version_number' => $offer->getPackageVersion()->getVersionNumber(),
                'price_amount_minor' => $offer->getPriceAmountMinor(),
                'currency' => $offer->getCurrency(),
                'billing_type' => $offer->getBillingType()->value,
                'billing_interval' => $offer->getBillingInterval()?->value,
                'target_type' => $offer->getTargetType()->value,
                'status' => $offer->getStatus()->value,
            ];
        }

        return new AdminPagedResult($items, $page, $pageSize, $total);
    }

    /**
     * @return array<string, mixed>
     */
    public function getOfferDetail(Uuid $actorId, Uuid $offerId): array
    {
        $this->actorGuard->requireCommerceView($actorId);
        $offer = $this->em->find(CommercialOffer::class, $offerId);
        if (!$offer instanceof CommercialOffer) {
            throw CommerceException::notFound();
        }
        $orderCount = (int) $this->em->createQueryBuilder()
            ->select('COUNT(DISTINCT oi.order)')
            ->from(CommerceOrderItem::class, 'oi')
            ->andWhere('oi.offer = :offer')->setParameter('offer', $offer->getId(), 'uuid')
            ->getQuery()->getSingleScalarResult();

        return [
            'id' => $offer->getId()->toRfc4122(),
            'code' => $offer->getCode(),
            'name' => $offer->getName(),
            'package_id' => $offer->getPackage()->getId()->toRfc4122(),
            'package_code' => $offer->getPackage()->getCode(),
            'package_name' => $offer->getPackage()->getName(),
            'version_number' => $offer->getPackageVersion()->getVersionNumber(),
            'price_amount_minor' => $offer->getPriceAmountMinor(),
            'currency' => $offer->getCurrency(),
            'billing_type' => $offer->getBillingType()->value,
            'billing_interval' => $offer->getBillingInterval()?->value,
            'target_type' => $offer->getTargetType()->value,
            'status' => $offer->getStatus()->value,
            'order_count' => $orderCount,
            'description' => $offer->getDescription(),
            'tax_rate_basis_points' => $offer->getTaxRateBasisPoints(),
            'valid_from' => $offer->getValidFrom(),
            'valid_until' => $offer->getValidUntil(),
            'package_version_id' => $offer->getPackageVersion()->getId()->toRfc4122(),
        ];
    }

    /**
     * @param array<string, mixed> $rawFilters
     *
     * @return AdminPagedResult<array<string, mixed>>
     */
    public function listOrders(Uuid $actorId, array $rawFilters = []): AdminPagedResult
    {
        $this->actorGuard->requireCommerceView($actorId);
        $filters = $this->pick($rawFilters, ['status', 'q', 'page', 'page_size']);
        $page = AdminPagination::normalizePage((int) ($filters['page'] ?? 1));
        $pageSize = AdminPagination::normalizePageSize((int) ($filters['page_size'] ?? AdminPagination::DEFAULT_PAGE_SIZE));

        $qb = $this->em->createQueryBuilder()
            ->select('o', 'u', 'i')
            ->from(CommerceOrder::class, 'o')
            ->leftJoin('o.user', 'u')
            ->leftJoin('o.institution', 'i');
        $status = null;
        if (isset($filters['status']) && \is_string($filters['status']) && '' !== $filters['status']) {
            $status = CommerceOrderStatus::tryFrom($filters['status']);
            if (!$status instanceof CommerceOrderStatus) {
                throw CommerceException::invalidInput('Invalid order status filter.');
            }
            $qb->andWhere('o.status = :status')->setParameter('status', $status);
        }
        if (isset($filters['q']) && \is_string($filters['q']) && '' !== trim($filters['q'])) {
            $q = '%'.mb_strtolower(trim($filters['q'])).'%';
            $qb->andWhere('LOWER(o.publicReference) LIKE :q OR LOWER(i.name) LIKE :q OR LOWER(u.firstName) LIKE :q OR LOWER(u.lastName) LIKE :q')
                ->setParameter('q', $q);
        }
        $countQb = $this->em->createQueryBuilder()->select('COUNT(o.id)')->from(CommerceOrder::class, 'o')
            ->leftJoin('o.user', 'u')->leftJoin('o.institution', 'i');
        if ($status instanceof CommerceOrderStatus) {
            $countQb->andWhere('o.status = :status')->setParameter('status', $status);
        }
        if (isset($filters['q']) && \is_string($filters['q']) && '' !== trim($filters['q'])) {
            $q = '%'.mb_strtolower(trim($filters['q'])).'%';
            $countQb->andWhere('LOWER(o.publicReference) LIKE :q OR LOWER(i.name) LIKE :q OR LOWER(u.firstName) LIKE :q OR LOWER(u.lastName) LIKE :q')
                ->setParameter('q', $q);
        }
        $total = (int) $countQb->getQuery()->getSingleScalarResult();

        /** @var list<CommerceOrder> $rows */
        $rows = $qb->orderBy('o.createdAt', 'DESC')->addOrderBy('o.id', 'DESC')
            ->setFirstResult(AdminPagination::offset($page, $pageSize))->setMaxResults($pageSize)
            ->getQuery()->getResult();

        $items = [];
        foreach ($rows as $order) {
            $items[] = $this->orderListRow($order);
        }

        return new AdminPagedResult($items, $page, $pageSize, $total);
    }

    /**
     * @return array<string, mixed>
     */
    public function getOrderDetail(Uuid $actorId, Uuid $orderId): array
    {
        $this->actorGuard->requireCommerceView($actorId);
        $order = $this->em->createQueryBuilder()
            ->select('o', 'u', 'i')
            ->from(CommerceOrder::class, 'o')
            ->leftJoin('o.user', 'u')->leftJoin('o.institution', 'i')
            ->andWhere('o.id = :id')->setParameter('id', $orderId, 'uuid')
            ->getQuery()->getOneOrNullResult();
        if (!$order instanceof CommerceOrder) {
            throw CommerceException::notFound();
        }

        /** @var list<CommerceOrderItem> $items */
        $items = $this->em->createQueryBuilder()
            ->select('oi', 'off', 'pkg')
            ->from(CommerceOrderItem::class, 'oi')
            ->innerJoin('oi.offer', 'off')
            ->innerJoin('off.package', 'pkg')
            ->andWhere('oi.order = :order')->setParameter('order', $order->getId(), 'uuid')
            ->orderBy('oi.id', 'ASC')->getQuery()->getResult();

        $itemRows = [];
        foreach ($items as $item) {
            $itemRows[] = [
                'offer_code' => $item->getOffer()->getCode(),
                'offer_name' => $item->getOffer()->getName(),
                'package_name' => $item->getOffer()->getPackage()->getName(),
                'quantity' => $item->getQuantity(),
                'line_total_minor' => $item->getLineTotalAmountMinor(),
                'currency' => $order->getCurrency(),
            ];
        }

        /** @var list<CommerceFulfillment> $fulfillments */
        $fulfillments = $this->em->createQueryBuilder()
            ->select('f')->from(CommerceFulfillment::class, 'f')
            ->andWhere('f.order = :order')->setParameter('order', $order->getId(), 'uuid')
            ->orderBy('f.createdAt', 'DESC')->getQuery()->getResult();
        $fulfillmentRows = [];
        foreach ($fulfillments as $fulfillment) {
            $fulfillmentRows[] = [
                'id' => $fulfillment->getId()->toRfc4122(),
                'status' => $fulfillment->getStatus()->value,
            ];
        }

        /** @var list<PaymentAttempt> $attempts */
        $attempts = $this->em->createQueryBuilder()
            ->select('a')->from(PaymentAttempt::class, 'a')
            ->andWhere('a.order = :order')->setParameter('order', $order->getId(), 'uuid')
            ->orderBy('a.createdAt', 'DESC')->getQuery()->getResult();
        $attemptRows = [];
        foreach ($attempts as $attempt) {
            $attemptRows[] = [
                'id' => $attempt->getId()->toRfc4122(),
                'status' => $attempt->getStatus()->value,
                'amount_minor' => $attempt->getAmountMinor(),
                'currency' => $attempt->getCurrency(),
            ];
        }

        return $this->orderListRow($order) + [
            'items' => $itemRows,
            'fulfillments' => $fulfillmentRows,
            'payment_attempts' => $attemptRows,
        ];
    }

    /**
     * @param array<string, mixed> $rawFilters
     *
     * @return AdminPagedResult<array<string, mixed>>
     */
    public function listSubscriptions(Uuid $actorId, array $rawFilters = []): AdminPagedResult
    {
        $this->actorGuard->requireCommerceView($actorId);
        $filters = $this->pick($rawFilters, ['status', 'q', 'page', 'page_size']);
        $page = AdminPagination::normalizePage((int) ($filters['page'] ?? 1));
        $pageSize = AdminPagination::normalizePageSize((int) ($filters['page_size'] ?? AdminPagination::DEFAULT_PAGE_SIZE));

        $qb = $this->em->createQueryBuilder()
            ->select('s', 'off', 'u', 'i')
            ->from(CommerceSubscription::class, 's')
            ->innerJoin('s.offer', 'off')
            ->leftJoin('s.user', 'u')->leftJoin('s.institution', 'i');
        $status = null;
        if (isset($filters['status']) && \is_string($filters['status']) && '' !== $filters['status']) {
            $status = CommerceSubscriptionStatus::tryFrom($filters['status']);
            if (!$status instanceof CommerceSubscriptionStatus) {
                throw CommerceException::invalidInput('Invalid subscription status filter.');
            }
            $qb->andWhere('s.status = :status')->setParameter('status', $status);
        }
        if (isset($filters['q']) && \is_string($filters['q']) && '' !== trim($filters['q'])) {
            $q = '%'.mb_strtolower(trim($filters['q'])).'%';
            $qb->andWhere('LOWER(off.code) LIKE :q OR LOWER(off.name) LIKE :q OR LOWER(i.name) LIKE :q OR LOWER(u.firstName) LIKE :q OR LOWER(u.lastName) LIKE :q')
                ->setParameter('q', $q);
        }
        $countQb = $this->em->createQueryBuilder()->select('COUNT(s.id)')->from(CommerceSubscription::class, 's')
            ->innerJoin('s.offer', 'off')->leftJoin('s.user', 'u')->leftJoin('s.institution', 'i');
        if ($status instanceof CommerceSubscriptionStatus) {
            $countQb->andWhere('s.status = :status')->setParameter('status', $status);
        }
        if (isset($filters['q']) && \is_string($filters['q']) && '' !== trim($filters['q'])) {
            $q = '%'.mb_strtolower(trim($filters['q'])).'%';
            $countQb->andWhere('LOWER(off.code) LIKE :q OR LOWER(off.name) LIKE :q OR LOWER(i.name) LIKE :q OR LOWER(u.firstName) LIKE :q OR LOWER(u.lastName) LIKE :q')
                ->setParameter('q', $q);
        }
        $total = (int) $countQb->getQuery()->getSingleScalarResult();
        /** @var list<CommerceSubscription> $rows */
        $rows = $qb->orderBy('s.updatedAt', 'DESC')->addOrderBy('s.id', 'DESC')
            ->setFirstResult(AdminPagination::offset($page, $pageSize))->setMaxResults($pageSize)
            ->getQuery()->getResult();

        $items = [];
        foreach ($rows as $subscription) {
            $items[] = $this->subscriptionRow($subscription);
        }

        return new AdminPagedResult($items, $page, $pageSize, $total);
    }

    /**
     * @return array<string, mixed>
     */
    public function getSubscriptionDetail(Uuid $actorId, Uuid $subscriptionId): array
    {
        $this->actorGuard->requireCommerceView($actorId);
        $subscription = $this->em->createQueryBuilder()
            ->select('s', 'off', 'u', 'i', 'ord')
            ->from(CommerceSubscription::class, 's')
            ->innerJoin('s.offer', 'off')
            ->leftJoin('s.user', 'u')->leftJoin('s.institution', 'i')
            ->leftJoin('s.order', 'ord')
            ->andWhere('s.id = :id')->setParameter('id', $subscriptionId, 'uuid')
            ->getQuery()->getOneOrNullResult();
        if (!$subscription instanceof CommerceSubscription) {
            throw CommerceException::notFound();
        }
        $row = $this->subscriptionRow($subscription);
        $order = $subscription->getOrder();
        $row['orders'] = [[
            'id' => $order->getId()->toRfc4122(),
            'public_reference' => $order->getPublicReference(),
            'status' => $order->getStatus()->value,
        ]];

        return $row;
    }

    /**
     * @param array<string, mixed> $rawFilters
     *
     * @return AdminPagedResult<array<string, mixed>>
     */
    public function listLicenses(Uuid $actorId, array $rawFilters = []): AdminPagedResult
    {
        $this->actorGuard->requireCommerceView($actorId);
        $filters = $this->pick($rawFilters, ['status', 'q', 'page', 'page_size']);
        $page = AdminPagination::normalizePage((int) ($filters['page'] ?? 1));
        $pageSize = AdminPagination::normalizePageSize((int) ($filters['page_size'] ?? AdminPagination::DEFAULT_PAGE_SIZE));

        $qb = $this->em->createQueryBuilder()
            ->select('l', 'p', 'u', 'i')
            ->from(AccessLicense::class, 'l')
            ->innerJoin('l.package', 'p')
            ->leftJoin('l.user', 'u')->leftJoin('l.institution', 'i');
        $status = null;
        if (isset($filters['status']) && \is_string($filters['status']) && '' !== $filters['status']) {
            $status = AccessLicenseStatus::tryFrom($filters['status']);
            if (!$status instanceof AccessLicenseStatus) {
                throw CommerceException::invalidInput('Invalid license status filter.');
            }
            $qb->andWhere('l.status = :status')->setParameter('status', $status);
        }
        if (isset($filters['q']) && \is_string($filters['q']) && '' !== trim($filters['q'])) {
            $q = '%'.mb_strtolower(trim($filters['q'])).'%';
            $qb->andWhere('LOWER(p.code) LIKE :q OR LOWER(p.name) LIKE :q OR LOWER(i.name) LIKE :q OR LOWER(u.firstName) LIKE :q OR LOWER(u.lastName) LIKE :q')
                ->setParameter('q', $q);
        }
        $countQb = $this->em->createQueryBuilder()->select('COUNT(l.id)')->from(AccessLicense::class, 'l')
            ->innerJoin('l.package', 'p')->leftJoin('l.user', 'u')->leftJoin('l.institution', 'i');
        if ($status instanceof AccessLicenseStatus) {
            $countQb->andWhere('l.status = :status')->setParameter('status', $status);
        }
        if (isset($filters['q']) && \is_string($filters['q']) && '' !== trim($filters['q'])) {
            $q = '%'.mb_strtolower(trim($filters['q'])).'%';
            $countQb->andWhere('LOWER(p.code) LIKE :q OR LOWER(p.name) LIKE :q OR LOWER(i.name) LIKE :q OR LOWER(u.firstName) LIKE :q OR LOWER(u.lastName) LIKE :q')
                ->setParameter('q', $q);
        }
        $total = (int) $countQb->getQuery()->getSingleScalarResult();
        /** @var list<AccessLicense> $rows */
        $rows = $qb->orderBy('l.updatedAt', 'DESC')->addOrderBy('l.id', 'DESC')
            ->setFirstResult(AdminPagination::offset($page, $pageSize))->setMaxResults($pageSize)
            ->getQuery()->getResult();

        $seatCounts = $this->activeSeatCountsByLicenseIds(array_map(
            static fn (AccessLicense $license): Uuid => $license->getId(),
            $rows,
        ));

        $items = [];
        foreach ($rows as $license) {
            $items[] = $this->licenseRow($license, $seatCounts[$license->getId()->toRfc4122()] ?? null);
        }

        return new AdminPagedResult($items, $page, $pageSize, $total);
    }

    /**
     * @return array<string, mixed>
     */
    public function getLicenseDetail(Uuid $actorId, Uuid $licenseId): array
    {
        $this->actorGuard->requireCommerceView($actorId);
        $license = $this->em->createQueryBuilder()
            ->select('l', 'p', 'u', 'i')
            ->from(AccessLicense::class, 'l')
            ->innerJoin('l.package', 'p')
            ->leftJoin('l.user', 'u')->leftJoin('l.institution', 'i')
            ->andWhere('l.id = :id')->setParameter('id', $licenseId, 'uuid')
            ->getQuery()->getOneOrNullResult();
        if (!$license instanceof AccessLicense) {
            throw CommerceException::notFound();
        }
        $seatCounts = $this->activeSeatCountsByLicenseIds([$license->getId()]);
        $row = $this->licenseRow($license, $seatCounts[$license->getId()->toRfc4122()] ?? null);
        /** @var list<InstitutionLicenseSeat> $seats */
        $seats = $this->em->createQueryBuilder()
            ->select('seat', 'su')
            ->from(InstitutionLicenseSeat::class, 'seat')
            ->innerJoin('seat.user', 'su')
            ->andWhere('seat.license = :license')->setParameter('license', $license->getId(), 'uuid')
            ->orderBy('seat.updatedAt', 'DESC')->getQuery()->getResult();
        $seatRows = [];
        foreach ($seats as $seat) {
            $user = $seat->getUser();
            $seatRows[] = [
                'student_name' => AdminCommercePii::personLabel($user->getFirstName(), $user->getLastName(), $user->getNormalizedEmail()),
                'status' => $seat->getStatus()->value,
            ];
        }
        $row['seats'] = $seatRows;

        return $row;
    }

    /**
     * @param list<Uuid> $packageIds
     *
     * @return array<string, AccessPackageVersion> keyed by package RFC4122 id
     */
    private function activeVersionsByPackageIds(array $packageIds): array
    {
        if ([] === $packageIds) {
            return [];
        }

        $qb = $this->em->createQueryBuilder()
            ->select('v', 'p')
            ->from(AccessPackageVersion::class, 'v')
            ->innerJoin('v.package', 'p')
            ->andWhere('v.status = :active')
            ->setParameter('active', AccessPackageVersionStatus::Active);
        $match = $qb->expr()->orX();
        foreach ($packageIds as $index => $id) {
            $parameter = 'package'.$index;
            $match->add('p.id = :'.$parameter);
            $qb->setParameter($parameter, $id, 'uuid');
        }
        /** @var list<AccessPackageVersion> $versions */
        $versions = $qb->andWhere($match)->getQuery()->getResult();

        $map = [];
        foreach ($versions as $version) {
            $map[$version->getPackage()->getId()->toRfc4122()] = $version;
        }

        return $map;
    }

    /**
     * @param class-string $class
     * @param list<Uuid>   $versionIds
     *
     * @return array<string, int> keyed by version RFC4122 id
     */
    private function grantCountsByVersionIds(string $class, array $versionIds): array
    {
        if ([] === $versionIds) {
            return [];
        }

        $qb = $this->em->createQueryBuilder()
            ->select('IDENTITY(g.version) AS versionId, COUNT(g.id) AS cnt')
            ->from($class, 'g')
            ->groupBy('g.version');
        $match = $qb->expr()->orX();
        foreach ($versionIds as $index => $id) {
            $parameter = 'version'.$index;
            $match->add('IDENTITY(g.version) = :'.$parameter);
            $qb->setParameter($parameter, $id, 'uuid');
        }
        /** @var list<array{versionId: Uuid|string, cnt: string|int}> $rows */
        $rows = $qb->andWhere($match)->getQuery()->getArrayResult();

        return $this->countMapFromRows($rows, 'versionId');
    }

    /**
     * @param list<Uuid> $licenseIds
     *
     * @return array<string, int> keyed by license RFC4122 id
     */
    private function activeSeatCountsByLicenseIds(array $licenseIds): array
    {
        if ([] === $licenseIds) {
            return [];
        }

        $qb = $this->em->createQueryBuilder()
            ->select('IDENTITY(seat.license) AS licenseId, COUNT(seat.id) AS cnt')
            ->from(InstitutionLicenseSeat::class, 'seat')
            ->andWhere('seat.status = :active')
            ->setParameter('active', InstitutionLicenseSeatStatus::Active)
            ->groupBy('seat.license');
        $match = $qb->expr()->orX();
        foreach ($licenseIds as $index => $id) {
            $parameter = 'license'.$index;
            $match->add('IDENTITY(seat.license) = :'.$parameter);
            $qb->setParameter($parameter, $id, 'uuid');
        }
        /** @var list<array{licenseId: Uuid|string, cnt: string|int}> $rows */
        $rows = $qb->andWhere($match)->getQuery()->getArrayResult();

        return $this->countMapFromRows($rows, 'licenseId');
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, int>
     */
    private function countMapFromRows(array $rows, string $idKey): array
    {
        $map = [];
        foreach ($rows as $row) {
            $id = $row[$idKey] ?? null;
            if ($id instanceof Uuid) {
                $key = $id->toRfc4122();
            } elseif (\is_string($id) && Uuid::isValid($id)) {
                $key = $id;
            } elseif (\is_string($id) && 16 === \strlen($id)) {
                // IDENTITY() on a binary(16) uuid column returns the raw bytes, not a Uuid object.
                $key = Uuid::fromBinary($id)->toRfc4122();
            } else {
                continue;
            }
            $map[$key] = (int) ($row['cnt'] ?? 0);
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    private function orderListRow(CommerceOrder $order): array
    {
        $user = $order->getUser();
        $institution = $order->getInstitution();
        if (null !== $institution) {
            $purchaserLabel = $institution->getName();
        } elseif (null !== $user) {
            $purchaserLabel = AdminCommercePii::personLabel($user->getFirstName(), $user->getLastName(), $user->getNormalizedEmail());
        } else {
            $purchaserLabel = '—';
        }

        return [
            'id' => $order->getId()->toRfc4122(),
            'public_reference' => $order->getPublicReference(),
            'purchaser_type' => $order->getPurchaserType()->value,
            'purchaser_label' => $purchaserLabel,
            'grand_total_amount_minor' => $order->getGrandTotalAmountMinor(),
            'currency' => $order->getCurrency(),
            'status' => $order->getStatus()->value,
            'created_at' => $order->getCreatedAt(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function subscriptionRow(CommerceSubscription $subscription): array
    {
        $user = $subscription->getUser();
        $institution = $subscription->getInstitution();
        if (null !== $institution) {
            $subscriberLabel = $institution->getName();
        } elseif (null !== $user) {
            $subscriberLabel = AdminCommercePii::personLabel($user->getFirstName(), $user->getLastName(), $user->getNormalizedEmail());
        } else {
            $subscriberLabel = '—';
        }

        return [
            'id' => $subscription->getId()->toRfc4122(),
            'subscriber_type' => $subscription->getSubscriberType()->value,
            'subscriber_label' => $subscriberLabel,
            'offer_code' => $subscription->getOffer()->getCode(),
            'offer_name' => $subscription->getOffer()->getName(),
            'status' => $subscription->getStatus()->value,
            'current_period_start' => $subscription->getCurrentPeriodStart(),
            'current_period_end' => $subscription->getCurrentPeriodEnd(),
            'cancellation_reason_code' => $subscription->getCancellationReasonCode()?->value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function licenseRow(AccessLicense $license, ?int $activeSeats = null): array
    {
        $user = $license->getUser();
        $institution = $license->getInstitution();
        if (null !== $institution) {
            $licenseeLabel = $institution->getName();
        } elseif (null !== $user) {
            $licenseeLabel = AdminCommercePii::personLabel($user->getFirstName(), $user->getLastName(), $user->getNormalizedEmail());
        } else {
            $licenseeLabel = '—';
        }

        $seatLimit = $license->getSeatLimit();
        if (null === $institution || null === $seatLimit) {
            $activeSeats = null;
        } elseif (null === $activeSeats) {
            $activeSeats = 0;
        }

        return [
            'id' => $license->getId()->toRfc4122(),
            'licensee_type' => $license->getLicenseeType()->value,
            'licensee_label' => $licenseeLabel,
            'source_type' => $license->getSourceType()->value,
            'package_code' => $license->getPackage()->getCode(),
            'package_name' => $license->getPackage()->getName(),
            'status' => $license->getStatus()->value,
            'valid_from' => $license->getValidFrom(),
            'valid_until' => $license->getValidUntil(),
            'seat_limit' => $seatLimit,
            'active_seats' => $activeSeats,
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @param list<string>         $keys
     *
     * @return array<string, mixed>
     */
    private function pick(array $raw, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            if (\array_key_exists($key, $raw)) {
                $out[$key] = $raw[$key];
            }
        }

        return $out;
    }
}
