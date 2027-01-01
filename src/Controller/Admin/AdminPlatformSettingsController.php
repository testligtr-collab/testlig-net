<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\PlatformSettings;
use App\Enum\PlatformBannerTone;
use App\Exception\PlatformSettingsException;
use App\FeatureFlag\FeatureFlag;
use App\PlatformSettings\PlatformSettingsManager;
use App\PlatformSettings\PlatformSettingsProvider;
use App\PlatformSettings\PlatformSettingsSnapshot;
use App\PlatformSettings\UploadStorageProviderChoice;
use App\Repository\SitePageRepository;
use App\Repository\StorageConnectionProbeRepository;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\StorageConnectionTester;
use App\Service\Admin\StorageInventoryQuery;
use App\Storage\StorageCredentialManager;
use App\Storage\StorageCredentialSource;
use App\Time\UtcInstant;
use App\Turnstile\TurnstileCredentialManager;
use App\Turnstile\TurnstilePolicy;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * SuperAdmin-only platform settings: maintenance mode, the site-wide announcement banner and feature flags.
 */
#[Route('/yonetim/bolum/ayarlar')]
#[IsGranted(AdminPermission::ADMIN_PLATFORM_SETTINGS_MANAGE)]
final class AdminPlatformSettingsController extends AdminBaseController
{
    private const CSRF_SAVE_ID = 'admin_platform_settings_save';
    private const CSRF_RESET_ID = 'admin_platform_settings_reset';
    private const CSRF_TEST_ID = 'admin_storage_connection_test';
    private const CSRF_CREDENTIAL_SAVE_ID = 'admin_storage_credential_save';
    private const CSRF_CREDENTIAL_REMOVE_ID = 'admin_storage_credential_remove';
    private const CSRF_TURNSTILE_SAVE_ID = 'admin_turnstile_credential_save';
    private const CSRF_TURNSTILE_TEST_ID = 'admin_turnstile_credential_test';
    private const CSRF_TURNSTILE_REMOVE_ID = 'admin_turnstile_credential_remove';
    private const TABS = ['bakim', 'duyuru', 'ozellikler', 'depolama', 'guvenlik'];
    private const TAB_SESSION_KEY = 'admin_platform_settings_tab';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly PlatformSettingsProvider $provider,
        private readonly PlatformSettingsManager $manager,
        private readonly SitePageRepository $pages,
        private readonly UploadStorageProviderChoice $uploadChoice,
        private readonly StorageConnectionTester $storageTester,
        private readonly StorageConnectionProbeRepository $probes,
        private readonly StorageInventoryQuery $inventory,
        private readonly StorageCredentialManager $credentials,
        private readonly StorageCredentialSource $credentialSource,
        private readonly TurnstileCredentialManager $turnstileCredentials,
        private readonly TurnstilePolicy $turnstilePolicy,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('', name: 'app_admin_platform_settings', methods: ['GET', 'POST'], priority: 10)]
    public function index(Request $request): Response
    {
        if (!$request->isMethod('POST')) {
            $session = $request->hasSession() ? $request->getSession() : null;
            $remembered = null !== $session ? $session->remove(self::TAB_SESSION_KEY) : null;
            $tab = $this->normalizeTab($request->query->getString('sekme') ?: (\is_string($remembered) ? $remembered : ''));

            return $this->renderIndex($this->provider->getFresh(), activeTab: $tab);
        }

        $payload = $request->request->all();
        $postedTab = $this->normalizeTab(\is_string($payload['active_tab'] ?? null) ? $payload['active_tab'] : '');
        $this->requireCsrfTokenPresent($payload);
        if (!$this->isCsrfTokenValid(self::CSRF_SAVE_ID, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
        }

        $expectedVersionRaw = trim($request->request->getString('expected_version'));
        if (1 !== preg_match('/^\d{1,9}$/', $expectedVersionRaw)) {
            return $this->renderIndex(
                $this->provider->getFresh(),
                'Form sürüm bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'error',
                $this->formValues($payload),
                $postedTab,
            );
        }

        $input = [
            'maintenance_enabled' => $payload['maintenance_enabled'] ?? null,
            'maintenance_confirm' => $payload['maintenance_confirm'] ?? null,
            'maintenance_message' => $payload['maintenance_message'] ?? null,
            'banner_enabled' => $payload['banner_enabled'] ?? null,
            'banner_text' => $payload['banner_text'] ?? null,
            'banner_tone' => $payload['banner_tone'] ?? null,
            'banner_link_page_id' => $payload['banner_link_page_id'] ?? null,
            'banner_starts_at' => $payload['banner_starts_at'] ?? null,
            'banner_ends_at' => $payload['banner_ends_at'] ?? null,
            // Only a submission that carries the feature section changes the flags.
            'feature_flags' => isset($payload['features_submitted']) ? (\is_array($payload['features'] ?? null) ? $payload['features'] : []) : null,
            'upload_storage_provider' => isset($payload['storage_submitted']) ? ($payload['upload_storage_provider'] ?? '') : null,
            'image_storage_provider' => isset($payload['storage_submitted']) ? ($payload['image_storage_provider'] ?? '') : null,
            'backup_storage_provider' => isset($payload['storage_submitted']) ? ($payload['backup_storage_provider'] ?? '') : null,
        ];

        try {
            $result = $this->manager->save($this->requireActorId(), (int) $expectedVersionRaw, $input);
            $this->addFlash(
                'success',
                $result->changed ? 'Platform ayarları kaydedildi.' : 'Platform ayarlarında değişiklik yok.',
            );

            if ($request->hasSession()) {
                $request->getSession()->set(self::TAB_SESSION_KEY, $postedTab);
            }

            return $this->redirectNoStore();
        } catch (PlatformSettingsException $e) {
            return $this->renderManagerError($e, $this->formValues($payload), $postedTab);
        }
    }

    #[Route('/sifirla', name: 'app_admin_platform_settings_reset', methods: ['POST'], priority: 10)]
    public function reset(Request $request): Response
    {
        $payload = $request->request->all();
        $this->requireCsrfTokenPresent($payload);
        if (!$this->isCsrfTokenValid(self::CSRF_RESET_ID, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
        }

        $expectedVersionRaw = trim($request->request->getString('expected_version'));
        if (1 !== preg_match('/^\d{1,9}$/', $expectedVersionRaw)) {
            return $this->renderIndex(
                $this->provider->getFresh(),
                'Form sürüm bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'error',
            );
        }

        try {
            $result = $this->manager->resetToDefault($this->requireActorId(), (int) $expectedVersionRaw);
            $this->addFlash(
                'success',
                $result->changed ? 'Varsayılana dönüldü: bakım modu kapalı, duyuru şeridi yok.' : 'Zaten kayıt yok; sıfırlanacak ayar bulunamadı.',
            );

            return $this->redirectNoStore();
        } catch (PlatformSettingsException $e) {
            return $this->renderManagerError($e, null, 'bakim');
        }
    }

    #[Route('/depolama/test', name: 'app_admin_storage_connection_test', methods: ['POST'], priority: 20)]
    public function testStorage(Request $request): Response
    {
        $payload = $request->request->all();
        $this->requireCsrfTokenPresent($payload);
        if (!$this->isCsrfTokenValid(self::CSRF_TEST_ID, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
        }

        $provider = $request->request->getString('provider');
        try {
            $ok = $this->storageTester->test($this->requireActorId(), $provider);
            $this->addFlash(
                $ok ? 'success' : 'error',
                $ok ? 'Bağlantı testi geçti.' : 'Bağlantı testi geçmedi. Ayar eksikse önce sunucu ayarını tamamlayın.',
            );
        } catch (PlatformSettingsException $e) {
            if (PlatformSettingsException::REASON_UNAUTHORIZED === $e->reason()) {
                throw $this->createAccessDeniedException($e->getMessage());
            }
            if (PlatformSettingsException::REASON_RATE_LIMITED === $e->reason()) {
                return $this->renderIndex($this->provider->getFresh(), $e->getMessage(), Response::HTTP_TOO_MANY_REQUESTS, 'error', null, 'depolama');
            }

            return $this->renderIndex($this->provider->getFresh(), $e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, 'error', null, 'depolama');
        }

        if ($request->hasSession()) {
            $request->getSession()->set(self::TAB_SESSION_KEY, 'depolama');
        }

        return $this->redirectNoStore();
    }

    #[Route('/depolama/bilgi', name: 'app_admin_storage_credential_save', methods: ['POST'], priority: 20)]
    public function saveStorageCredentials(Request $request): Response
    {
        return $this->handleCredentialPost($request, false);
    }

    #[Route('/depolama/bilgi/kaldir', name: 'app_admin_storage_credential_remove', methods: ['POST'], priority: 20)]
    public function removeStorageCredentials(Request $request): Response
    {
        return $this->handleCredentialPost($request, true);
    }

    #[Route('/guvenlik/anahtar', name: 'app_admin_turnstile_credential_save', methods: ['POST'], priority: 20)]
    public function saveTurnstileCredentials(Request $request): Response
    {
        return $this->handleTurnstilePost($request, 'save');
    }

    #[Route('/guvenlik/test', name: 'app_admin_turnstile_credential_test', methods: ['POST'], priority: 20)]
    public function testTurnstileCredentials(Request $request): Response
    {
        return $this->handleTurnstilePost($request, 'test');
    }

    #[Route('/guvenlik/anahtar/kaldir', name: 'app_admin_turnstile_credential_remove', methods: ['POST'], priority: 20)]
    public function removeTurnstileCredentials(Request $request): Response
    {
        return $this->handleTurnstilePost($request, 'remove');
    }

    private function handleTurnstilePost(Request $request, string $mode): Response
    {
        $payload = $request->request->all();
        $this->requireCsrfTokenPresent($payload);
        $csrfId = match ($mode) {
            'test' => self::CSRF_TURNSTILE_TEST_ID,
            'remove' => self::CSRF_TURNSTILE_REMOVE_ID,
            default => self::CSRF_TURNSTILE_SAVE_ID,
        };
        if (!$this->isCsrfTokenValid($csrfId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
        }

        try {
            if ('test' === $mode) {
                $this->turnstileCredentials->test($this->requireActorId());
                $this->addFlash('success', 'Robot doğrulaması anahtarı geçerli.');
            } elseif ('remove' === $mode) {
                $confirmed = \in_array($payload['confirm_remove'] ?? null, ['1', 'on', 'true', 1, true], true);
                $this->turnstileCredentials->remove($this->requireActorId(), $request->request->getString('current_password'), $confirmed);
                $this->addFlash('success', 'Robot doğrulaması anahtarları kaldırıldı.');
            } else {
                $this->turnstileCredentials->save(
                    $this->requireActorId(),
                    $request->request->getString('site_key'),
                    $request->request->getString('secret_key'),
                    $request->request->getString('current_password'),
                );
                $this->addFlash('success', 'Robot doğrulaması anahtarları kaydedildi.');
            }
        } catch (PlatformSettingsException $e) {
            if (PlatformSettingsException::REASON_UNAUTHORIZED === $e->reason()) {
                throw $this->createAccessDeniedException($e->getMessage());
            }
            if (PlatformSettingsException::REASON_RATE_LIMITED === $e->reason()) {
                return $this->renderIndex($this->provider->getFresh(), $e->getMessage(), Response::HTTP_TOO_MANY_REQUESTS, 'error', null, 'guvenlik');
            }

            return $this->renderIndex($this->provider->getFresh(), $e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, 'error', null, 'guvenlik');
        }

        if ($request->hasSession()) {
            $request->getSession()->set(self::TAB_SESSION_KEY, 'guvenlik');
        }

        return $this->redirectNoStore();
    }

    private function handleCredentialPost(Request $request, bool $remove): Response
    {
        $payload = $request->request->all();
        $this->requireCsrfTokenPresent($payload);
        $csrfId = $remove ? self::CSRF_CREDENTIAL_REMOVE_ID : self::CSRF_CREDENTIAL_SAVE_ID;
        if (!$this->isCsrfTokenValid($csrfId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
        }

        $provider = $request->request->getString('provider');
        $password = $request->request->getString('current_password');
        try {
            if ($remove) {
                $confirmed = \in_array($payload['confirm_remove'] ?? null, ['1', 'on', 'true', 1, true], true);
                $this->credentials->remove($this->requireActorId(), $provider, $password, $confirmed);
                $this->addFlash('success', 'Bağlantı bilgileri kaldırıldı.');
            } else {
                $this->credentials->save($this->requireActorId(), $provider, [
                    'zone' => $request->request->getString('zone'),
                    'access_key' => $request->request->getString('access_key'),
                    'account_id' => $request->request->getString('account_id'),
                    'access_key_id' => $request->request->getString('access_key_id'),
                    'secret_access_key' => $request->request->getString('secret_access_key'),
                    'bucket' => $request->request->getString('bucket'),
                ], $password);
                $this->addFlash('success', 'Bağlantı bilgileri kaydedildi.');
            }
        } catch (PlatformSettingsException $e) {
            if (PlatformSettingsException::REASON_UNAUTHORIZED === $e->reason()) {
                throw $this->createAccessDeniedException($e->getMessage());
            }
            if (PlatformSettingsException::REASON_RATE_LIMITED === $e->reason()) {
                return $this->renderIndex($this->provider->getFresh(), $e->getMessage(), Response::HTTP_TOO_MANY_REQUESTS, 'error', null, 'depolama');
            }

            return $this->renderIndex($this->provider->getFresh(), $e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, 'error', null, 'depolama');
        }

        if ($request->hasSession()) {
            $request->getSession()->set(self::TAB_SESSION_KEY, 'depolama');
        }

        return $this->redirectNoStore();
    }

    private function redirectNoStore(): Response
    {
        $redirect = $this->redirectToRoute('app_admin_platform_settings', [], Response::HTTP_SEE_OTHER);
        $this->applyNoStore($redirect);

        return $redirect;
    }

    /**
     * @param array<string, string|bool|list<string>|null>|null $form
     */
    private function renderManagerError(PlatformSettingsException $e, ?array $form, string $activeTab): Response
    {
        if (PlatformSettingsException::REASON_UNAUTHORIZED === $e->reason()) {
            throw $this->createAccessDeniedException($e->getMessage());
        }
        if (PlatformSettingsException::REASON_CONFLICT === $e->reason()) {
            return $this->renderIndex($this->provider->getFresh(), $e->getMessage(), Response::HTTP_CONFLICT, 'warning', null, $activeTab);
        }

        return $this->renderIndex($this->provider->getFresh(), $e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, 'error', $form, $activeTab);
    }

    private function normalizeTab(string $tab): string
    {
        return \in_array($tab, self::TABS, true) ? $tab : self::TABS[0];
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @return array<string, string|bool|list<string>|null>
     */
    private function formValues(array $payload): array
    {
        $str = static fn (string $key): string => \is_string($payload[$key] ?? null) ? $payload[$key] : '';
        $flag = static fn (string $key): bool => \in_array($payload[$key] ?? null, ['1', 'on', 'true', 1, true], true);

        return [
            'maintenance_enabled' => $flag('maintenance_enabled'),
            'maintenance_message' => $str('maintenance_message'),
            'banner_enabled' => $flag('banner_enabled'),
            'banner_text' => $str('banner_text'),
            'banner_tone' => $str('banner_tone'),
            'banner_link_page_id' => $str('banner_link_page_id'),
            'banner_starts_at' => $str('banner_starts_at'),
            'banner_ends_at' => $str('banner_ends_at'),
            'features' => isset($payload['features_submitted'])
                ? array_values(array_filter(\is_array($payload['features'] ?? null) ? $payload['features'] : [], 'is_string'))
                : null,
        ];
    }

    /**
     * @return array<string, string|bool|list<string>|null>
     */
    private function formFromSnapshot(PlatformSettingsSnapshot $snapshot): array
    {
        $local = static fn (?\DateTimeImmutable $at): string => null === $at ? '' : UtcInstant::formatForUser($at, PlatformSettingsManager::DISPLAY_ZONE, 'Y-m-d\TH:i');

        return [
            'maintenance_enabled' => $snapshot->maintenanceEnabled,
            'maintenance_message' => $snapshot->maintenanceMessage,
            'banner_enabled' => $snapshot->bannerEnabled,
            'banner_text' => $snapshot->bannerText,
            'banner_tone' => $snapshot->bannerTone->value,
            'banner_link_page_id' => $snapshot->bannerLinkPageId ?? '',
            'banner_starts_at' => $local($snapshot->bannerStartsAt),
            'banner_ends_at' => $local($snapshot->bannerEndsAt),
            'features' => $this->enabledFeatureKeys($snapshot),
        ];
    }

    /**
     * @return list<string>
     */
    private function enabledFeatureKeys(PlatformSettingsSnapshot $snapshot): array
    {
        $keys = [];
        foreach (FeatureFlag::cases() as $flag) {
            if ($snapshot->isFeatureEnabled($flag)) {
                $keys[] = $flag->value;
            }
        }

        return $keys;
    }

    /**
     * @param array<string, string|bool|list<string>|null>|null $form submitted values to echo back after a validation error
     */
    private function renderIndex(
        PlatformSettingsSnapshot $snapshot,
        ?string $errorMessage = null,
        int $status = Response::HTTP_OK,
        string $errorTone = 'error',
        ?array $form = null,
        string $activeTab = 'bakim',
    ): Response {
        $values = $form ?? $this->formFromSnapshot($snapshot);
        // A rejected submission without the feature section falls back to the stored states.
        $values['features'] ??= $this->enabledFeatureKeys($snapshot);
        $tone = PlatformBannerTone::tryFrom(\is_string($values['banner_tone'] ?? null) ? $values['banner_tone'] : '') ?? PlatformBannerTone::Info;

        return $this->renderAdmin('admin/platform_settings/index.html.twig', [
            'snapshot' => $snapshot,
            'form' => $values,
            'tones' => PlatformBannerTone::cases(),
            'feature_flags' => FeatureFlag::cases(),
            'preview_tone' => $tone->value,
            'published_pages' => $this->pages->findPublishedPickerList(),
            'limits' => [
                'maintenance_message' => PlatformSettings::MAINTENANCE_MESSAGE_MAX,
                'banner_text' => PlatformSettings::BANNER_TEXT_MAX,
            ],
            'default_maintenance_message' => PlatformSettings::DEFAULT_MAINTENANCE_MESSAGE,
            'error_message' => $errorMessage,
            'error_tone' => $errorTone,
            'active_tab' => $this->normalizeTab($activeTab),
            'csrf_save_id' => self::CSRF_SAVE_ID,
            'csrf_reset_id' => self::CSRF_RESET_ID,
            'csrf_test_id' => self::CSRF_TEST_ID,
            'csrf_credential_save_id' => self::CSRF_CREDENTIAL_SAVE_ID,
            'csrf_credential_remove_id' => self::CSRF_CREDENTIAL_REMOVE_ID,
            'storage' => $this->storageView($snapshot),
            'turnstile' => $this->turnstileView(),
            'csrf_turnstile_save_id' => self::CSRF_TURNSTILE_SAVE_ID,
            'csrf_turnstile_test_id' => self::CSRF_TURNSTILE_TEST_ID,
            'csrf_turnstile_remove_id' => self::CSRF_TURNSTILE_REMOVE_ID,
            'updated_at_local' => null !== $snapshot->updatedAt
                ? UtcInstant::formatForUser($snapshot->updatedAt, PlatformSettingsManager::DISPLAY_ZONE, 'd.m.Y H:i')
                : null,
        ], new Response(status: $status));
    }

    /**
     * @return array{active: string, providers: list<array<string, mixed>>, files: list<array<string, mixed>>}
     */
    private function storageView(PlatformSettingsSnapshot $snapshot): array
    {
        $active = $this->uploadChoice->forDocuments();
        $probes = $this->probes->all();
        $providers = [];
        foreach ([
            'local' => ['label' => 'Sunucu diski', 'description' => 'Dosyalar sitenin kendi sunucusunda durur. Kurulum gerektirmez, alan sınırlıdır.'],
            'bunny' => ['label' => 'Bunny.net', 'description' => 'Dosyalar Bunny depolama alanında durur. Büyük dosyalar ve video için önerilir.'],
            'r2' => ['label' => 'Cloudflare R2', 'description' => 'Dosyalar Cloudflare R2 deposunda durur.'],
        ] as $code => $copy) {
            $configured = $this->storageTester->isConfigured($code);
            $probe = $probes[$code] ?? null;
            $selectable = $code === $active || ($configured && true === ($probe['succeeded'] ?? false));
            $providers[] = [
                'code' => $code,
                'label' => $copy['label'],
                'description' => $copy['description'],
                'configured' => $configured,
                'active' => $code === $active,
                'selectable' => $selectable,
                'selected' => ($snapshot->uploadStorageProvider ?? $active) === $code,
                'probe_ok' => $probe['succeeded'] ?? null,
                'probe_at' => isset($probe['tested_at'])
                    ? UtcInstant::formatForUser($probe['tested_at'], PlatformSettingsManager::DISPLAY_ZONE, 'd.m.Y H:i')
                    : null,
            ];
        }

        $selectableCodes = array_column(array_filter($providers, static fn (array $p): bool => $p['selectable']), 'code');
        $routes = [];
        foreach ([
            'image_storage_provider' => ['label' => 'Soru görselleri', 'default' => 'Dokümanlarla aynı', 'value' => $snapshot->imageStorageProvider],
            'backup_storage_provider' => ['label' => 'Veritabanı yedekleri', 'default' => 'Otomatik (R2, yoksa Bunny)', 'value' => $snapshot->backupStorageProvider],
        ] as $field => $copy) {
            $options = [['code' => '', 'label' => $copy['default'], 'selected' => null === $copy['value'], 'selectable' => true]];
            foreach ($providers as $provider) {
                $label = 'backup_storage_provider' === $field && 'local' === $provider['code'] ? 'Yalnız sunucu' : $provider['label'];
                $options[] = [
                    'code' => $provider['code'],
                    'label' => $label,
                    'selected' => $copy['value'] === $provider['code'],
                    'selectable' => $copy['value'] === $provider['code'] || 'local' === $provider['code'] || \in_array($provider['code'], $selectableCodes, true),
                ];
            }
            $routes[] = ['field' => $field, 'label' => $copy['label'], 'options' => $options];
        }

        return [
            'active' => $active,
            'providers' => $providers,
            'routes' => $routes,
            'files' => $this->inventory->rows(),
            'credentials' => [
                'bunny' => $this->credentialCard('bunny'),
                'r2' => $this->credentialCard('r2'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function credentialCard(string $provider): array
    {
        $display = $this->credentialSource->display($provider);
        $secrets = [];
        foreach ($display['secrets'] as $field => $secret) {
            $updated = null;
            if (\is_string($secret['updated_at'] ?? null) && '' !== $secret['updated_at']) {
                $updated = UtcInstant::formatForUser(
                    new \DateTimeImmutable($secret['updated_at'], new \DateTimeZone('UTC')),
                    PlatformSettingsManager::DISPLAY_ZONE,
                    'd.m.Y H:i',
                );
            }
            $last4 = \is_string($secret['last4'] ?? null) ? $secret['last4'] : '';
            $secrets[$field] = [
                'saved' => $secret['saved'],
                'label' => '' !== $last4
                    ? 'Kayıtlı · son 4: ••••'.$last4.($updated ? ' · '.$updated : '')
                    : 'Kayıtlı',
            ];
        }

        return [
            'origin' => $display['origin'],
            'reentry' => $display['reentry'],
            'zone' => $display['zone'],
            'account_id' => $display['account_id'],
            'bucket' => $display['bucket'],
            'secrets' => $secrets,
            'saved' => 'panel' === $display['origin'],
        ];
    }

    /**
     * @return array{site_key: string, secret_saved: bool, secret_label: string, reentry: bool, saved: bool, ready: bool}
     */
    private function turnstileView(): array
    {
        $turnstile = $this->credentialSource->turnstile();
        $display = $this->credentialSource->display('turnstile');
        $secret = $display['secrets']['secret_key'] ?? null;
        $last4 = \is_array($secret) && \is_string($secret['last4'] ?? null) ? $secret['last4'] : '';
        $saved = '' !== $turnstile['secret_key'] || $turnstile['reentry'] || '' !== $last4;

        return [
            'site_key' => $turnstile['site_key'],
            'secret_saved' => $saved,
            'secret_label' => '' !== $last4 ? 'Kayıtlı · son 4: ••••'.$last4 : ($saved ? 'Kayıtlı' : 'Kayıtlı değil'),
            'reentry' => $turnstile['reentry'],
            'saved' => $saved,
            'ready' => $this->turnstilePolicy->keysReady(),
        ];
    }
}
