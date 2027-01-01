<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\AccessPackage;
use App\Entity\AccessPackageVersion;
use App\Entity\CommercialOffer;
use App\Enum\AccessEntitlementFailureReason;
use App\Enum\AccessPackageCatalogResourceKind;
use App\Enum\AccessPackageStatus;
use App\Enum\AccessPackageTargetType;
use App\Enum\CommerceFailureReason;
use App\Enum\CommercialOfferBillingInterval;
use App\Enum\CommercialOfferBillingType;
use App\Enum\CommercialOfferStatus;
use App\Enum\GradeLevel;
use App\Exception\AccessEntitlementException;
use App\Exception\CommerceException;
use App\Exception\MoneyException;
use App\Http\LenientInt;
use App\Repository\AccessPackageRepository;
use App\Repository\AccessPackageVersionRepository;
use App\Repository\CommercialOfferRepository;
use App\Security\AdminPermission;
use App\Service\AccessPackageManager;
use App\Service\AccessPackageVersionManager;
use App\Service\Admin\AdminNavBuilder;
use App\Service\CommercialOfferManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Super-admin package and offer writes. Read screens stay on the commerce catalog controller.
 */
#[IsGranted(AdminPermission::ADMIN_COMMERCE_MANAGE)]
final class AdminPackageManagementController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly AccessPackageManager $packages,
        private readonly AccessPackageVersionManager $versions,
        private readonly CommercialOfferManager $offers,
        private readonly AccessPackageRepository $packageRepository,
        private readonly AccessPackageVersionRepository $versionRepository,
        private readonly CommercialOfferRepository $offerRepository,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/paketler/yeni', name: 'app_admin_package_new', methods: ['GET', 'POST'])]
    public function newPackage(Request $request): Response
    {
        $values = $this->emptyPackageValues();
        if ($request->isMethod('POST')) {
            $this->assertCsrf($request, 'admin_package_create');
            $values = $this->packageValuesFromRequest($request);
            try {
                $package = $this->packages->create(
                    $this->requireActorUser(),
                    $values['code'],
                    $values['name'],
                    $this->nullableText($values['description']),
                    $this->targetType($values['target_type']),
                    $this->optionalPositiveInt($values['default_validity_days']),
                    $this->optionalPositiveInt($values['default_seat_limit']),
                    'admin_package_create',
                );
                $this->addFlash('success', 'Paket taslak olarak kaydedildi.');

                return $this->redirectToRoute('app_admin_package_detail', ['id' => $package->getId()->toRfc4122()]);
            } catch (AccessEntitlementException|CommerceException|\InvalidArgumentException $e) {
                return $this->renderPackageForm($values, false, $this->userMessage($e), Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        return $this->renderPackageForm($values, false, null, Response::HTTP_OK);
    }

    #[Route('/yonetim/paketler/{id}/duzenle', name: 'app_admin_package_edit', methods: ['GET', 'POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function editPackage(Request $request, Uuid $id): Response
    {
        $package = $this->requirePackage($id);
        if (AccessPackageStatus::Retired === $package->getStatus()) {
            throw $this->createNotFoundException('Bu paket artık düzenlenemez.');
        }
        $values = $this->packageValuesFromEntity($package);
        if ($request->isMethod('POST')) {
            $this->assertCsrf($request, 'admin_package_edit_'.$id->toRfc4122());
            $values = $this->packageValuesFromRequest($request);
            $values['code'] = $package->getCode();
            $values['target_type'] = $package->getTargetType()->value;
            try {
                $this->packages->updateDraftFields(
                    $package,
                    $this->requireActorUser(),
                    $values['name'],
                    $this->nullableText($values['description']),
                    $this->optionalPositiveInt($values['default_validity_days']),
                    $this->optionalPositiveInt($values['default_seat_limit']),
                    'admin_package_update',
                );
                $this->addFlash('success', 'Paket bilgileri güncellendi.');

                return $this->redirectToRoute('app_admin_package_detail', ['id' => $id->toRfc4122()]);
            } catch (AccessEntitlementException|CommerceException|\InvalidArgumentException $e) {
                return $this->renderPackageForm($values, true, $this->userMessage($e), Response::HTTP_UNPROCESSABLE_ENTITY, $id);
            }
        }

        return $this->renderPackageForm($values, true, null, Response::HTTP_OK, $id);
    }

    #[Route('/yonetim/paketler/{id}/satis-ac', name: 'app_admin_package_activate', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function activatePackage(Request $request, Uuid $id): Response
    {
        $this->assertCsrf($request, 'admin_package_activate_'.$id->toRfc4122());
        try {
            $this->packages->activate($this->requirePackage($id), $this->requireActorUser(), 'admin_package_activate');
            $this->addFlash('success', 'Paket satışa açıldı.');
        } catch (AccessEntitlementException $e) {
            $this->addFlash('error', $this->userMessage($e));
        }

        return $this->redirectToRoute('app_admin_package_detail', ['id' => $id->toRfc4122()]);
    }

    #[Route('/yonetim/paketler/{id}/satis-durdur', name: 'app_admin_package_retire_confirm', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function confirmRetirePackage(Uuid $id): Response
    {
        $package = $this->requirePackage($id);

        return $this->renderConfirm(
            'Paketin satışını durdur',
            'Bu paket yeni satışa kapanır. Mevcut siparişlerin fiyatı değişmez.',
            'Satışı durdur',
            $this->generateUrl('app_admin_package_retire', ['id' => $id->toRfc4122()]),
            'admin_package_retire_'.$id->toRfc4122(),
            $this->generateUrl('app_admin_package_detail', ['id' => $id->toRfc4122()]),
            $package->getName(),
        );
    }

    #[Route('/yonetim/paketler/{id}/satis-durdur', name: 'app_admin_package_retire', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function retirePackage(Request $request, Uuid $id): Response
    {
        $this->assertCsrf($request, 'admin_package_retire_'.$id->toRfc4122());
        if ('1' !== $request->request->getString('confirm')) {
            $this->addFlash('error', 'Satışı durdurmak için onayı işaretleyin.');

            return $this->redirectToRoute('app_admin_package_retire_confirm', ['id' => $id->toRfc4122()]);
        }
        try {
            $this->packages->retire($this->requirePackage($id), $this->requireActorUser(), 'admin_package_retire');
            $this->addFlash('success', 'Paketin satışı durduruldu.');
        } catch (AccessEntitlementException $e) {
            $this->addFlash('error', $this->userMessage($e));
        }

        return $this->redirectToRoute('app_admin_package_detail', ['id' => $id->toRfc4122()]);
    }

    #[Route('/yonetim/paketler/{id}/sil', name: 'app_admin_package_delete_confirm', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function confirmDeletePackage(Uuid $id): Response
    {
        $package = $this->requirePackage($id);

        return $this->renderConfirm(
            'Taslak paketi sil',
            'Yalnız satışı olmayan taslak silinir. Bu işlem geri alınamaz.',
            'Paketi sil',
            $this->generateUrl('app_admin_package_delete', ['id' => $id->toRfc4122()]),
            'admin_package_delete_'.$id->toRfc4122(),
            $this->generateUrl('app_admin_package_detail', ['id' => $id->toRfc4122()]),
            $package->getName(),
        );
    }

    #[Route('/yonetim/paketler/{id}/sil', name: 'app_admin_package_delete', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function deletePackage(Request $request, Uuid $id): Response
    {
        $this->assertCsrf($request, 'admin_package_delete_'.$id->toRfc4122());
        if ('1' !== $request->request->getString('confirm')) {
            $this->addFlash('error', 'Silmek için onayı işaretleyin.');

            return $this->redirectToRoute('app_admin_package_delete_confirm', ['id' => $id->toRfc4122()]);
        }
        try {
            $this->packages->deleteUnsoldDraft($this->requirePackage($id), $this->requireActorUser(), 'admin_package_delete');
            $this->addFlash('success', 'Taslak paket silindi.');

            return $this->redirectToRoute('app_admin_packages');
        } catch (AccessEntitlementException $e) {
            if (AccessEntitlementFailureReason::Conflict === $e->getReason()
                || AccessEntitlementFailureReason::InvalidTransition === $e->getReason()
            ) {
                $this->addFlash('error', 'Satışı olan veya taslak olmayan paket silinemez.');

                return $this->redirectToRoute('app_admin_package_detail', ['id' => $id->toRfc4122()]);
            }
            $this->addFlash('error', $this->userMessage($e));

            return $this->redirectToRoute('app_admin_package_detail', ['id' => $id->toRfc4122()]);
        }
    }

    #[Route('/yonetim/paketler/{id}/surum', name: 'app_admin_package_version_create', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function createVersion(Request $request, Uuid $id): Response
    {
        $this->assertCsrf($request, 'admin_package_version_'.$id->toRfc4122());
        $package = $this->requirePackage($id);
        try {
            $this->versions->createDraftVersion(
                $package,
                $this->requireActorUser(),
                $package->getDefaultValidityDays(),
                $package->getDefaultSeatLimit(),
                'admin_version_create',
            );
            $this->addFlash('success', 'Yeni sürüm taslak olarak hazırlandı.');
        } catch (AccessEntitlementException $e) {
            $this->addFlash('error', $this->userMessage($e));
        }

        return $this->redirectToRoute('app_admin_package_detail', ['id' => $id->toRfc4122()]);
    }

    #[Route('/yonetim/paketler/{id}/surum/{versionId}/kapsam', name: 'app_admin_package_version_grant', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}', 'versionId' => '[0-9a-fA-F-]{36}'])]
    public function grantVersion(Request $request, Uuid $id, Uuid $versionId): Response
    {
        $this->assertCsrf($request, 'admin_package_grant_'.$versionId->toRfc4122());
        $version = $this->requireVersionForPackage($id, $versionId);
        try {
            $grade = GradeLevel::tryFrom(LenientInt::get($request->request, 'grade_level'));
            if (!$grade instanceof GradeLevel) {
                throw new \InvalidArgumentException('Sınıf seçin.');
            }
            $this->versions->addCatalogGrant(
                $version,
                AccessPackageCatalogResourceKind::Assessment,
                null,
                $grade,
                $this->requireActorUser(),
                'admin_version_grant',
            );
            $this->addFlash('success', 'Sürüme sınıf kapsamı eklendi.');
        } catch (AccessEntitlementException|\InvalidArgumentException $e) {
            $this->addFlash('error', $this->userMessage($e));
        }

        return $this->redirectToRoute('app_admin_package_detail', ['id' => $id->toRfc4122()]);
    }

    #[Route('/yonetim/paketler/{id}/surum/{versionId}/yayinla', name: 'app_admin_package_version_activate', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}', 'versionId' => '[0-9a-fA-F-]{36}'])]
    public function activateVersion(Request $request, Uuid $id, Uuid $versionId): Response
    {
        $this->assertCsrf($request, 'admin_package_version_activate_'.$versionId->toRfc4122());
        try {
            $this->versions->activate(
                $this->requireVersionForPackage($id, $versionId),
                $this->requireActorUser(),
                'admin_version_activate',
            );
            $this->addFlash('success', 'Sürüm yayına alındı.');
        } catch (AccessEntitlementException $e) {
            $this->addFlash('error', $this->userMessage($e));
        }

        return $this->redirectToRoute('app_admin_package_detail', ['id' => $id->toRfc4122()]);
    }

    #[Route('/yonetim/paketler/{id}/teklif/yeni', name: 'app_admin_offer_new', methods: ['GET', 'POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function newOffer(Request $request, Uuid $id): Response
    {
        $package = $this->requirePackage($id);
        $activeVersion = $this->versionRepository->findActiveForPackage($id);
        $values = $this->emptyOfferValues($activeVersion?->getId()->toRfc4122() ?? '');
        if ($request->isMethod('POST')) {
            $this->assertCsrf($request, 'admin_offer_create_'.$id->toRfc4122());
            $values = $this->offerValuesFromRequest($request);
            try {
                if (!$activeVersion instanceof AccessPackageVersion) {
                    throw CommerceException::invalidInput('Offers require an active package version.');
                }
                $offer = $this->offers->createDraft(
                    $this->requireActorUser(),
                    $activeVersion,
                    $values['code'],
                    $values['name'],
                    $this->nullableText($values['description']),
                    $this->billingType($values['billing_type']),
                    $this->billingInterval($values['billing_type'], $values['billing_interval']),
                    $this->priceMinor($values['price_amount_minor']),
                    'TRY',
                    $this->taxBasisPoints($values['tax_rate_basis_points']),
                    'admin_offer_create',
                    $this->optionalDate($values['valid_from']),
                    $this->optionalDate($values['valid_until'], endOfDay: true),
                );
                $this->addFlash('success', 'Teklif taslak olarak kaydedildi.');

                return $this->redirectToRoute('app_admin_offer_detail', ['id' => $offer->getId()->toRfc4122()]);
            } catch (CommerceException|MoneyException|\InvalidArgumentException $e) {
                return $this->renderOfferForm($package, $values, false, $this->userMessage($e), Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        return $this->renderOfferForm($package, $values, false, null, Response::HTTP_OK);
    }

    #[Route('/yonetim/teklifler/{id}/duzenle', name: 'app_admin_offer_edit', methods: ['GET', 'POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function editOffer(Request $request, Uuid $id): Response
    {
        $offer = $this->requireOffer($id);
        if (CommercialOfferStatus::Draft !== $offer->getStatus()) {
            throw $this->createNotFoundException('Yalnız taslak teklif düzenlenir.');
        }
        $package = $offer->getPackage();
        $values = $this->offerValuesFromEntity($offer);
        if ($request->isMethod('POST')) {
            $this->assertCsrf($request, 'admin_offer_edit_'.$id->toRfc4122());
            $values = $this->offerValuesFromRequest($request);
            $values['code'] = $offer->getCode();
            try {
                $this->offers->updateDraft(
                    $offer,
                    $this->requireActorUser(),
                    $values['name'],
                    $this->nullableText($values['description']),
                    $this->billingType($values['billing_type']),
                    $this->billingInterval($values['billing_type'], $values['billing_interval']),
                    $this->priceMinor($values['price_amount_minor']),
                    $this->taxBasisPoints($values['tax_rate_basis_points']),
                    'admin_offer_update',
                    $this->optionalDate($values['valid_from']),
                    $this->optionalDate($values['valid_until'], endOfDay: true),
                );
                $this->addFlash('success', 'Teklif güncellendi.');

                return $this->redirectToRoute('app_admin_offer_detail', ['id' => $id->toRfc4122()]);
            } catch (CommerceException|MoneyException|\InvalidArgumentException $e) {
                return $this->renderOfferForm($package, $values, true, $this->userMessage($e), Response::HTTP_UNPROCESSABLE_ENTITY, $id);
            }
        }

        return $this->renderOfferForm($package, $values, true, null, Response::HTTP_OK, $id);
    }

    #[Route('/yonetim/teklifler/{id}/satis-ac', name: 'app_admin_offer_activate', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function activateOffer(Request $request, Uuid $id): Response
    {
        $this->assertCsrf($request, 'admin_offer_activate_'.$id->toRfc4122());
        try {
            $this->offers->activate($this->requireOffer($id), $this->requireActorUser(), 'admin_offer_activate');
            $this->addFlash('success', 'Teklif satışa açıldı.');
        } catch (CommerceException $e) {
            $this->addFlash('error', $this->userMessage($e));
        }

        return $this->redirectToRoute('app_admin_offer_detail', ['id' => $id->toRfc4122()]);
    }

    #[Route('/yonetim/teklifler/{id}/satis-durdur', name: 'app_admin_offer_retire_confirm', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function confirmRetireOffer(Uuid $id): Response
    {
        $offer = $this->requireOffer($id);

        return $this->renderConfirm(
            'Teklifin satışını durdur',
            'Bu teklif yeni siparişe kapanır. Mevcut siparişlerin fiyatı değişmez.',
            'Satışı durdur',
            $this->generateUrl('app_admin_offer_retire', ['id' => $id->toRfc4122()]),
            'admin_offer_retire_'.$id->toRfc4122(),
            $this->generateUrl('app_admin_offer_detail', ['id' => $id->toRfc4122()]),
            $offer->getName(),
        );
    }

    #[Route('/yonetim/teklifler/{id}/satis-durdur', name: 'app_admin_offer_retire', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function retireOffer(Request $request, Uuid $id): Response
    {
        $this->assertCsrf($request, 'admin_offer_retire_'.$id->toRfc4122());
        if ('1' !== $request->request->getString('confirm')) {
            $this->addFlash('error', 'Satışı durdurmak için onayı işaretleyin.');

            return $this->redirectToRoute('app_admin_offer_retire_confirm', ['id' => $id->toRfc4122()]);
        }
        try {
            $this->offers->retire($this->requireOffer($id), $this->requireActorUser(), 'admin_offer_retire');
            $this->addFlash('success', 'Teklifin satışı durduruldu.');
        } catch (CommerceException $e) {
            $this->addFlash('error', $this->userMessage($e));
        }

        return $this->redirectToRoute('app_admin_offer_detail', ['id' => $id->toRfc4122()]);
    }

    /**
     * @param array<string, string> $values
     */
    private function renderPackageForm(array $values, bool $editing, ?string $error, int $status, ?Uuid $id = null): Response
    {
        return $this->renderAdmin('admin/commerce/package_form.html.twig', [
            'values' => $values,
            'editing' => $editing,
            'error' => $error,
            'package_id' => $id?->toRfc4122(),
            'token_id' => $editing && null !== $id ? 'admin_package_edit_'.$id->toRfc4122() : 'admin_package_create',
        ], new Response('', $status));
    }

    /**
     * @param array<string, string> $values
     */
    private function renderOfferForm(AccessPackage $package, array $values, bool $editing, ?string $error, int $status, ?Uuid $offerId = null): Response
    {
        return $this->renderAdmin('admin/commerce/offer_form.html.twig', [
            'package' => [
                'id' => $package->getId()->toRfc4122(),
                'name' => $package->getName(),
            ],
            'values' => $values,
            'editing' => $editing,
            'error' => $error,
            'offer_id' => $offerId?->toRfc4122(),
            'token_id' => $editing && null !== $offerId
                ? 'admin_offer_edit_'.$offerId->toRfc4122()
                : 'admin_offer_create_'.$package->getId()->toRfc4122(),
        ], new Response('', $status));
    }

    private function renderConfirm(
        string $title,
        string $description,
        string $submitLabel,
        string $action,
        string $tokenId,
        string $backHref,
        string $subject,
    ): Response {
        return $this->renderAdmin('admin/commerce/confirm_action.html.twig', [
            'title' => $title,
            'description' => $description,
            'submit_label' => $submitLabel,
            'action' => $action,
            'token_id' => $tokenId,
            'back_href' => $backHref,
            'subject' => $subject,
        ]);
    }

    private function assertCsrf(Request $request, string $tokenId): void
    {
        $payload = $request->request->all();
        $this->requireCsrfTokenPresent($payload);
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
        }
    }

    private function requirePackage(Uuid $id): AccessPackage
    {
        $package = $this->packageRepository->findOneById($id);
        if (!$package instanceof AccessPackage) {
            throw $this->createNotFoundException('Kayıt bulunamadı.');
        }

        return $package;
    }

    private function requireOffer(Uuid $id): CommercialOffer
    {
        $offer = $this->offerRepository->findOneById($id);
        if (!$offer instanceof CommercialOffer) {
            throw $this->createNotFoundException('Kayıt bulunamadı.');
        }

        return $offer;
    }

    private function requireVersionForPackage(Uuid $packageId, Uuid $versionId): AccessPackageVersion
    {
        $version = $this->versionRepository->find($versionId);
        if (!$version instanceof AccessPackageVersion || !$version->getPackage()->getId()->equals($packageId)) {
            throw $this->createNotFoundException('Kayıt bulunamadı.');
        }

        return $version;
    }

    /**
     * @return array<string, string>
     */
    private function emptyPackageValues(): array
    {
        return [
            'code' => '',
            'name' => '',
            'description' => '',
            'target_type' => AccessPackageTargetType::Individual->value,
            'default_validity_days' => '',
            'default_seat_limit' => '',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function packageValuesFromEntity(AccessPackage $package): array
    {
        return [
            'code' => $package->getCode(),
            'name' => $package->getName(),
            'description' => $package->getDescription() ?? '',
            'target_type' => $package->getTargetType()->value,
            'default_validity_days' => null === $package->getDefaultValidityDays() ? '' : (string) $package->getDefaultValidityDays(),
            'default_seat_limit' => null === $package->getDefaultSeatLimit() ? '' : (string) $package->getDefaultSeatLimit(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function packageValuesFromRequest(Request $request): array
    {
        return [
            'code' => $request->request->getString('code'),
            'name' => $request->request->getString('name'),
            'description' => $request->request->getString('description'),
            'target_type' => $request->request->getString('target_type'),
            'default_validity_days' => $request->request->getString('default_validity_days'),
            'default_seat_limit' => $request->request->getString('default_seat_limit'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function emptyOfferValues(string $versionId): array
    {
        return [
            'code' => '',
            'name' => '',
            'description' => '',
            'billing_type' => CommercialOfferBillingType::OneTime->value,
            'billing_interval' => '',
            'price_amount_minor' => '',
            'tax_rate_basis_points' => '2000',
            'valid_from' => '',
            'valid_until' => '',
            'package_version_id' => $versionId,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function offerValuesFromEntity(CommercialOffer $offer): array
    {
        return [
            'code' => $offer->getCode(),
            'name' => $offer->getName(),
            'description' => $offer->getDescription() ?? '',
            'billing_type' => $offer->getBillingType()->value,
            'billing_interval' => null === $offer->getBillingInterval() ? '' : $offer->getBillingInterval()->value,
            'price_amount_minor' => (string) $offer->getPriceAmountMinor(),
            'tax_rate_basis_points' => (string) $offer->getTaxRateBasisPoints(),
            'valid_from' => $offer->getValidFrom()?->format('Y-m-d') ?? '',
            'valid_until' => $offer->getValidUntil()?->format('Y-m-d') ?? '',
            'package_version_id' => $offer->getPackageVersion()->getId()->toRfc4122(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function offerValuesFromRequest(Request $request): array
    {
        return [
            'code' => $request->request->getString('code'),
            'name' => $request->request->getString('name'),
            'description' => $request->request->getString('description'),
            'billing_type' => $request->request->getString('billing_type'),
            'billing_interval' => $request->request->getString('billing_interval'),
            'price_amount_minor' => $request->request->getString('price_amount_minor'),
            'tax_rate_basis_points' => $request->request->getString('tax_rate_basis_points'),
            'valid_from' => $request->request->getString('valid_from'),
            'valid_until' => $request->request->getString('valid_until'),
            'package_version_id' => $request->request->getString('package_version_id'),
        ];
    }

    private function targetType(string $raw): AccessPackageTargetType
    {
        $type = AccessPackageTargetType::tryFrom($raw);
        if (!$type instanceof AccessPackageTargetType) {
            throw new \InvalidArgumentException('Paket türünü seçin.');
        }

        return $type;
    }

    private function billingType(string $raw): CommercialOfferBillingType
    {
        $type = CommercialOfferBillingType::tryFrom($raw);
        if (!$type instanceof CommercialOfferBillingType) {
            throw new \InvalidArgumentException('Faturalama türünü seçin.');
        }

        return $type;
    }

    private function billingInterval(string $billingType, string $raw): ?CommercialOfferBillingInterval
    {
        if (CommercialOfferBillingType::OneTime->value === $billingType) {
            return null;
        }
        $interval = CommercialOfferBillingInterval::tryFrom($raw);
        if (!$interval instanceof CommercialOfferBillingInterval) {
            throw new \InvalidArgumentException('Yinelenen teklif için süre seçin.');
        }

        return $interval;
    }

    private function optionalPositiveInt(string $raw): ?int
    {
        $raw = trim($raw);
        if ('' === $raw) {
            return null;
        }
        if (1 !== preg_match('/^[1-9]\d{0,8}$/', $raw)) {
            throw new \InvalidArgumentException('Süre ve kullanıcı sayısı tam sayı olmalıdır.');
        }

        return (int) $raw;
    }

    private function priceMinor(string $raw): int
    {
        $raw = trim($raw);
        if (1 !== preg_match('/^[1-9]\d{0,11}$/', $raw)) {
            throw new \InvalidArgumentException('Fiyat kuruş olarak tam sayı olmalıdır.');
        }

        return (int) $raw;
    }

    private function taxBasisPoints(string $raw): int
    {
        $raw = trim($raw);
        if (1 !== preg_match('/^\d{1,5}$/', $raw)) {
            throw new \InvalidArgumentException('Vergi oranı tam sayı olmalıdır.');
        }
        $value = (int) $raw;
        if ($value > 10000) {
            throw new \InvalidArgumentException('Vergi oranı 0 ile 10000 arasında olmalıdır.');
        }

        return $value;
    }

    private function optionalDate(string $raw, bool $endOfDay = false): ?\DateTimeImmutable
    {
        $raw = trim($raw);
        if ('' === $raw) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, new \DateTimeZone('UTC'));
        if (!$date instanceof \DateTimeImmutable || $date->format('Y-m-d') !== $raw) {
            throw new \InvalidArgumentException('Tarih yıl-ay-gün olarak yazılmalıdır.');
        }

        return $endOfDay ? $date->setTime(23, 59, 59) : $date;
    }

    private function nullableText(string $raw): ?string
    {
        $raw = trim($raw);

        return '' === $raw ? null : $raw;
    }

    private function userMessage(\Throwable $e): string
    {
        if ($e instanceof \InvalidArgumentException) {
            return $e->getMessage();
        }
        if ($e instanceof MoneyException) {
            return 'Fiyat kuruş olarak tam sayı olmalıdır.';
        }
        if ($e instanceof AccessEntitlementException) {
            return match ($e->getReason()) {
                AccessEntitlementFailureReason::Unauthorized => 'Bu işlem için yetkiniz yok.',
                AccessEntitlementFailureReason::NotFound => 'Kayıt bulunamadı.',
                AccessEntitlementFailureReason::InvalidTransition => 'Bu durum değişikliği yapılamaz.',
                AccessEntitlementFailureReason::Conflict => 'Kayıt şu an değiştirilemedi.',
                default => 'Bilgiler kaydedilemedi. Alanları kontrol edin.',
            };
        }
        if ($e instanceof CommerceException) {
            return match ($e->getReason()) {
                CommerceFailureReason::Unauthorized => 'Bu işlem için yetkiniz yok.',
                CommerceFailureReason::NotFound => 'Kayıt bulunamadı.',
                CommerceFailureReason::InvalidTransition => 'Bu durum değişikliği yapılamaz.',
                CommerceFailureReason::ValidityPolicyMissing => 'Tek seferlik teklif için pakette erişim süresi gerekir.',
                default => 'Bilgiler kaydedilemedi. Alanları kontrol edin.',
            };
        }

        return 'Bilgiler kaydedilemedi.';
    }
}
