<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Exception\PlatformSettingsException;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\FeatureFlags;
use App\GoogleLogin\GoogleLogin;
use App\PlatformSettings\PlatformSettingsManager;
use App\PlatformSettings\PlatformSettingsProvider;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Giriş ve kayıt yöntemleri: one place to see and switch every sign-in / sign-up method.
 * Switches go through PlatformSettingsManager::setFeature (authorization, version check, audit).
 */
final class AdminAuthMethodsController extends AdminBaseController
{
    private const CSRF_ID = 'admin_auth_methods';
    /** Flags this screen may switch; anything else is refused. */
    private const SWITCHABLE = [FeatureFlag::Registration, FeatureFlag::GoogleSignup, FeatureFlag::MicrosoftSignup];

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly FeatureFlags $flags,
        private readonly GoogleLogin $google,
        private readonly \App\MicrosoftLogin\MicrosoftLogin $microsoft,
        private readonly PlatformSettingsManager $manager,
        private readonly PlatformSettingsProvider $provider,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/giris-yontemleri', name: 'app_admin_auth_methods', methods: ['GET'])]
    #[IsGranted(AdminPermission::ADMIN_PLATFORM_SETTINGS_MANAGE)]
    public function index(): Response
    {
        $this->requireSuperAdmin();
        $googleReady = $this->google->isAvailable();
        $googleSettings = $this->google->settings();

        return $this->renderAdmin('admin/auth_methods.html.twig', [
            'version' => $this->provider->getFresh()->version,
            'csrf_id' => self::CSRF_ID,
            'registration_on' => $this->flags->isEnabled(FeatureFlag::Registration),
            'google_ready' => $googleReady,
            'google_configured' => null !== $googleSettings && '' !== $googleSettings->getClientId(),
            'google_signup_on' => $this->flags->isEnabled(FeatureFlag::GoogleSignup),
            'microsoft_ready' => $this->microsoft->isAvailable(),
            'microsoft_configured' => null !== ($ms = $this->microsoft->settings()) && '' !== $ms->getClientId(),
            'microsoft_signup_on' => $this->flags->isEnabled(FeatureFlag::MicrosoftSignup),
        ]);
    }

    #[Route('/yonetim/giris-yontemleri/{key}', name: 'app_admin_auth_methods_toggle', methods: ['POST'], requirements: ['key' => '[a-z_]{3,40}'])]
    #[IsGranted(AdminPermission::ADMIN_PLATFORM_SETTINGS_MANAGE)]
    public function toggle(Request $request, string $key): Response
    {
        $this->requireSuperAdmin();
        if (!$this->isCsrfTokenValid(self::CSRF_ID, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }
        $flag = FeatureFlag::tryFrom($key);
        if (null === $flag || !\in_array($flag, self::SWITCHABLE, true)) {
            throw new NotFoundHttpException('Not Found');
        }
        $enable = '1' === $request->request->getString('enabled');
        $version = $request->request->getString('expected_version');

        if (FeatureFlag::GoogleSignup === $flag && $enable && !$this->google->isAvailable()) {
            $this->addFlash('error', 'Google ile kaydı açmak için önce Google ile giriş bağlantısını kur ve aç.');
        } elseif (FeatureFlag::MicrosoftSignup === $flag && $enable && !$this->microsoft->isAvailable()) {
            $this->addFlash('error', 'Hotmail/Outlook ile kaydı açmak için önce Hotmail/Outlook ile giriş bağlantısını kur ve aç.');
        } elseif (1 !== preg_match('/^\d{1,9}$/', $version)) {
            $this->addFlash('error', 'Form sürüm bilgisi geçersiz; sayfayı yenileyip tekrar deneyin.');
        } else {
            try {
                $result = $this->manager->setFeature($this->requireActorId(), (int) $version, $flag, $enable);
                $this->addFlash('success', $result->changed ? \sprintf('%s %s.', $flag->label(), $enable ? 'açıldı' : 'kapatıldı') : 'Değişiklik yok.');
            } catch (PlatformSettingsException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }
        }
        $redirect = $this->redirectToRoute('app_admin_auth_methods', [], Response::HTTP_SEE_OTHER);
        $this->applyNoStore($redirect);

        return $redirect;
    }

    private function requireSuperAdmin(): void
    {
        $this->requireActorUser();
        if (!$this->isGranted('ROLE_SUPER_ADMIN')) {
            throw new AccessDeniedHttpException();
        }
    }
}
