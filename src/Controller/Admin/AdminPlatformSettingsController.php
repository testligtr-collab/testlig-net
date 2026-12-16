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
use App\Repository\SitePageRepository;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Time\UtcInstant;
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
    private const TABS = ['bakim', 'duyuru', 'ozellikler'];
    private const TAB_SESSION_KEY = 'admin_platform_settings_tab';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly PlatformSettingsProvider $provider,
        private readonly PlatformSettingsManager $manager,
        private readonly SitePageRepository $pages,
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
            'updated_at_local' => null !== $snapshot->updatedAt
                ? UtcInstant::formatForUser($snapshot->updatedAt, PlatformSettingsManager::DISPLAY_ZONE, 'd.m.Y H:i')
                : null,
        ], new Response(status: $status));
    }
}
