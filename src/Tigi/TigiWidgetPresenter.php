<?php

declare(strict_types=1);

namespace App\Tigi;

use App\Entity\User;
use App\Enum\TigiSection;
use App\Repository\TigiSettingRepository;
use App\Repository\TigiUnansweredDayRepository;
use App\Repository\UserTigiPreferenceRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Builds the role-scoped Tigi widget payload. Question text never leaves the browser.
 */
final class TigiWidgetPresenter
{
    /** @var list<string> */
    public const HIDDEN_ROUTES = [
        'app_student_test_solve',
        'app_interactive_player',
        'app_interactive_play',
        'app_admin_payments',
        'app_admin_payment_detail',
        'app_admin_orders',
        'app_admin_order_detail',
        'app_admin_packages',
        'app_admin_package_detail',
        'app_admin_package_new',
        'app_admin_package_edit',
    ];

    public function __construct(
        private readonly RequestStack $requests,
        private readonly TokenStorageInterface $tokens,
        private readonly TigiSettingRepository $settings,
        private readonly TigiAudience $audience,
        private readonly TigiWidgetCache $cache,
        private readonly TigiRouteAccess $routes,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly TigiUnansweredDayRepository $unanswered,
        private readonly UserTigiPreferenceRepository $preferences,
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function payload(): ?array
    {
        $request = $this->requests->getCurrentRequest();
        if (!$request instanceof Request || $this->hidden($request)) {
            return null;
        }
        $setting = $this->settings->findCurrent();
        if (null === $setting || !$setting->isEnabled()) {
            return null;
        }

        $user = $this->tokens->getToken()?->getUser();
        $role = $this->audience->sectionFor($user instanceof User ? $user : null);
        $sections = [TigiSection::Genel];
        if ($role instanceof TigiSection) {
            $sections[] = $role;
        }

        $answers = [];
        $chips = [];
        foreach ($sections as $section) {
            $cached = $this->cache->section($section);
            foreach ($cached['answers'] as $answer) {
                $buttons = [];
                foreach ($answer['buttons'] as $button) {
                    $href = $this->routes->pathIfAllowed($button['route']);
                    if (null === $href) {
                        continue;
                    }
                    $buttons[] = ['etiket' => $button['etiket'], 'href' => $href];
                }
                $answers[] = [
                    'source_id' => $answer['source_id'],
                    'section' => $answer['section'],
                    'soru' => $answer['question'],
                    'anahtar' => $answer['keywords'],
                    'yanit' => $answer['answer'],
                    'dugmeler' => $buttons,
                ];
            }
            foreach ($cached['chips'] as $chip) {
                $chips[] = $chip;
            }
        }

        $whatsapp = null;
        if ($setting->isWhatsappButtonEnabled() && '' !== $setting->getWhatsappNumber()) {
            $whatsapp = 'https://wa.me/'.$setting->getWhatsappNumber();
        }

        $hesap = null;
        if ($user instanceof User) {
            $pref = $this->preferences->findForUser($user);
            if (null !== $pref) {
                $hesap = [
                    'tigi' => $pref->showsTigi(),
                    'whatsapp' => $pref->showsWhatsapp(),
                ];
            }
        }

        return [
            'karsilama' => $setting->getGreetingText(),
            'bilinmeyen' => $setting->getUnknownText(),
            'konu_disi' => $setting->getOffTopicText(),
            'kisisel' => $setting->getPersonalWarningText(),
            'rol' => $role?->value,
            'yanitlar' => $answers,
            'cipler' => $chips,
            'olay' => '/tigi/olay',
            'token' => $this->csrf->getToken('tigi_olay')->getValue(),
            'whatsapp' => $whatsapp,
            'destek' => $this->routes->pathIfAllowed('app_support_new') ?? $this->routes->pathIfAllowed('app_contact'),
            'kayit' => $this->routes->pathIfAllowed('app_register'),
            'gizlenebilir' => $setting->allowsUserHide(),
            'mobil_gizli' => $setting->isMobileHiddenDefault(),
            'hesap' => $hesap,
        ];
    }

    public function unansweredLast30Days(): int
    {
        return $this->unanswered->sumLastDays(30, new \DateTimeImmutable('now'));
    }

    private function hidden(Request $request): bool
    {
        $route = $request->attributes->get('_route');
        if (!\is_string($route)) {
            return false;
        }
        if (\in_array($route, self::HIDDEN_ROUTES, true)) {
            return true;
        }

        return str_contains($route, 'checkout') || str_contains($route, 'odeme');
    }
}
