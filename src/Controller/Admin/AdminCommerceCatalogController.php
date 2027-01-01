<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\CommerceFailureReason;
use App\Exception\CommerceException;
use App\Http\LenientInt;
use App\Security\AdminPermission;
use App\Service\Admin\AdminCommerceCatalogQuery;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\AdminPackageChangeLog;
use App\Service\Admin\AdminPagination;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[IsGranted(AdminPermission::ADMIN_COMMERCE_VIEW)]
final class AdminCommerceCatalogController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly AdminCommerceCatalogQuery $commerceQuery,
        private readonly AdminPackageChangeLog $packageChangeLog,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/paketler', name: 'app_admin_packages', methods: ['GET'])]
    public function packages(Request $request): Response
    {
        return $this->renderList(
            $request,
            'packages',
            'admin/commerce/packages_list.html.twig',
            $this->commerceQuery->listPackages(...),
            fn (): array => ['stats' => $this->commerceQuery->packageStatusCounts($this->requireActorId())],
        );
    }

    #[Route('/yonetim/paketler/{id}', name: 'app_admin_package_detail', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function packageDetail(Uuid $id): Response
    {
        return $this->renderDetail(
            'admin/commerce/packages_detail.html.twig',
            'package',
            fn () => $this->commerceQuery->getPackageDetail($this->requireActorId(), $id),
            fn (): array => ['timeline' => $this->packageChangeLog->recent($this->requireActorId(), $id)],
        );
    }

    #[Route('/yonetim/teklifler', name: 'app_admin_offers', methods: ['GET'])]
    public function offers(Request $request): Response
    {
        return $this->renderList($request, 'offers', 'admin/commerce/offers_list.html.twig', $this->commerceQuery->listOffers(...));
    }

    #[Route('/yonetim/teklifler/{id}', name: 'app_admin_offer_detail', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function offerDetail(Uuid $id): Response
    {
        return $this->renderDetail('admin/commerce/offers_detail.html.twig', 'offer', fn () => $this->commerceQuery->getOfferDetail($this->requireActorId(), $id));
    }

    #[Route('/yonetim/siparisler', name: 'app_admin_orders', methods: ['GET'])]
    public function orders(Request $request): Response
    {
        return $this->renderList($request, 'orders', 'admin/commerce/orders_list.html.twig', $this->commerceQuery->listOrders(...));
    }

    #[Route('/yonetim/siparisler/{id}', name: 'app_admin_order_detail', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function orderDetail(Uuid $id): Response
    {
        return $this->renderDetail('admin/commerce/orders_detail.html.twig', 'order', fn () => $this->commerceQuery->getOrderDetail($this->requireActorId(), $id));
    }

    #[Route('/yonetim/abonelikler', name: 'app_admin_subscriptions', methods: ['GET'])]
    public function subscriptions(Request $request): Response
    {
        return $this->renderList($request, 'subscriptions', 'admin/commerce/subscriptions_list.html.twig', $this->commerceQuery->listSubscriptions(...));
    }

    #[Route('/yonetim/abonelikler/{id}', name: 'app_admin_subscription_detail', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function subscriptionDetail(Uuid $id): Response
    {
        return $this->renderDetail('admin/commerce/subscriptions_detail.html.twig', 'subscription', fn () => $this->commerceQuery->getSubscriptionDetail($this->requireActorId(), $id));
    }

    #[Route('/yonetim/lisanslar', name: 'app_admin_licenses', methods: ['GET'])]
    public function licenses(Request $request): Response
    {
        return $this->renderList($request, 'licenses', 'admin/commerce/licenses_list.html.twig', $this->commerceQuery->listLicenses(...));
    }

    #[Route('/yonetim/lisanslar/{id}', name: 'app_admin_license_detail', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function licenseDetail(Uuid $id): Response
    {
        return $this->renderDetail('admin/commerce/licenses_detail.html.twig', 'license', fn () => $this->commerceQuery->getLicenseDetail($this->requireActorId(), $id));
    }

    /**
     * @param callable(Uuid, array<string, mixed>): mixed $list
     * @param (callable(): array<string, mixed>)|null     $extra additional view variables (loaded after the list succeeded)
     */
    private function renderList(Request $request, string $key, string $template, callable $list, ?callable $extra = null): Response
    {
        $filters = [
            'status' => $request->query->getString('status') ?: null,
            'q' => $request->query->getString('q') ?: null,
            'page' => LenientInt::get($request->query, 'page', 1),
            'page_size' => LenientInt::get($request->query, 'page_size', AdminPagination::DEFAULT_PAGE_SIZE),
        ];
        try {
            $result = $list($this->requireActorId(), $filters);
        } catch (CommerceException $e) {
            if (CommerceFailureReason::InvalidInput === $e->getReason()) {
                throw $this->createNotFoundException('Geçersiz filtre.', $e);
            }
            $this->mapCommerceException($e);
        }

        return $this->renderAdmin($template, [
            'result' => $result,
            'filters' => $filters,
            'commerce_key' => $key,
        ] + (null === $extra ? [] : $this->loadExtra($extra)));
    }

    /**
     * @param callable(): array<string, mixed>        $loader
     * @param (callable(): array<string, mixed>)|null $extra  additional view variables (loaded after the detail succeeded)
     */
    private function renderDetail(string $template, string $var, callable $loader, ?callable $extra = null): Response
    {
        try {
            $view = $loader();
        } catch (CommerceException $e) {
            $this->mapCommerceException($e);
        }

        return $this->renderAdmin($template, [$var => $view] + (null === $extra ? [] : $this->loadExtra($extra)));
    }

    /**
     * @param callable(): array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function loadExtra(callable $extra): array
    {
        try {
            return $extra();
        } catch (CommerceException $e) {
            $this->mapCommerceException($e);
        }
    }
}
