<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\TigiChannel;
use App\Enum\TigiSection;
use App\Http\LenientInt;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Tigi\TigiAdminManager;
use App\Tigi\TigiRouteAllowlist;
use App\Tigi\TigiWidgetPresenter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[IsGranted(AdminPermission::ADMIN_TIGI_MANAGE)]
final class AdminTigiController extends AdminBaseController
{
    private const ID = '[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly TigiAdminManager $tigi,
        private readonly TigiWidgetPresenter $widget,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/tigi', name: 'app_admin_tigi', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $section = $this->section($request->query->getString('bolum', 'genel'));
        $tab = $request->query->getString('sekme', 'yanitlar');
        if (!\in_array($tab, ['yanitlar', 'cipler', 'ayarlar', 'whatsapp'], true)) {
            $tab = 'yanitlar';
        }
        $preview = null;
        if ($request->isMethod('POST')) {
            $this->assertCsrf($request, 'admin_tigi_preview');
            try {
                $preview = $this->tigi->preview($section, $request->request->getString('soru'));
            } catch (\InvalidArgumentException $exception) {
                throw new BadRequestHttpException($exception->getMessage(), $exception);
            }
        }

        $active = $this->triState($request->query->getString('durum'));
        $review = '1' === $request->query->getString('onay') ? true : null;

        return $this->renderAdmin('admin/tigi/index.html.twig', [
            'section' => $section,
            'sections' => TigiSection::cases(),
            'tab' => $tab,
            'query' => $request->query->getString('q'),
            'durum' => $request->query->getString('durum'),
            'onay' => $request->query->getString('onay'),
            'answers' => $this->tigi->listAnswers($section, trim($request->query->getString('q')), $active, $review),
            'chips' => $this->tigi->listChips($section),
            'settings' => $this->tigi->settings(),
            'preview' => $preview,
            'preview_question' => $request->request->getString('soru'),
            'routes' => TigiRouteAllowlist::ROUTES,
            'unanswered_30' => $this->widget->unansweredLast30Days(),
        ]);
    }

    #[Route('/yonetim/tigi/yanit/yeni', name: 'app_admin_tigi_answer_new', methods: ['GET', 'POST'])]
    public function create(Request $request): Response
    {
        $section = $this->section($request->query->getString('bolum', $request->request->getString('bolum', 'genel')));
        if ($request->isMethod('POST')) {
            $this->assertCsrf($request, 'admin_tigi_answer_save');
            try {
                $answer = $this->tigi->createAnswer(
                    $this->requireActorId(),
                    $section,
                    $this->channel($request->request->getString('kanal', 'ikisi')),
                    $request->request->getString('soru'),
                    $this->keywords($request->request->getString('anahtar')),
                    $request->request->getString('yanit'),
                    $this->buttons($request),
                    max(1, LenientInt::get($request->request, 'sira', 1)),
                    $request->request->getBoolean('aktif'),
                    $request->request->getBoolean('kontrol'),
                );
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('danger', $exception->getMessage());

                return $this->redirectToRoute('app_admin_tigi_answer_new', ['bolum' => $section->value]);
            }
            $this->addFlash('success', 'Yanıt kaydedildi.');

            return $this->redirectToRoute('app_admin_tigi_answer', ['id' => $answer->getId()->toRfc4122()]);
        }

        return $this->renderAdmin('admin/tigi/form.html.twig', [
            'section' => $section,
            'answer' => null,
            'routes' => TigiRouteAllowlist::ROUTES,
            'channels' => TigiChannel::cases(),
        ]);
    }

    #[Route('/yonetim/tigi/yanit/{id}', name: 'app_admin_tigi_answer', methods: ['GET', 'POST'], requirements: ['id' => self::ID])]
    public function edit(Request $request, string $id): Response
    {
        $answer = $this->tigi->answer(Uuid::fromString($id));
        if ($request->isMethod('POST')) {
            $this->assertCsrf($request, 'admin_tigi_answer_save');
            try {
                $this->tigi->updateAnswer(
                    $this->requireActorId(),
                    $answer->getId(),
                    $this->channel($request->request->getString('kanal', 'ikisi')),
                    $request->request->getString('soru'),
                    $this->keywords($request->request->getString('anahtar')),
                    $request->request->getString('yanit'),
                    $this->buttons($request),
                    max(1, LenientInt::get($request->request, 'sira', 1)),
                    $request->request->getBoolean('aktif'),
                    $request->request->getBoolean('kontrol'),
                );
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('danger', $exception->getMessage());

                return $this->redirectToRoute('app_admin_tigi_answer', ['id' => $id]);
            }
            $this->addFlash('success', 'Yanıt güncellendi.');

            return $this->redirectToRoute('app_admin_tigi_answer', ['id' => $id]);
        }

        return $this->renderAdmin('admin/tigi/form.html.twig', [
            'section' => $answer->getSection(),
            'answer' => $answer,
            'routes' => TigiRouteAllowlist::ROUTES,
            'channels' => TigiChannel::cases(),
        ]);
    }

    #[Route('/yonetim/tigi/cipler', name: 'app_admin_tigi_chips', methods: ['POST'])]
    public function chips(Request $request): Response
    {
        $this->assertCsrf($request, 'admin_tigi_chips');
        $section = $this->section($request->request->getString('bolum', 'genel'));
        $labels = $request->request->all('cip');
        $clean = [];
        foreach ($labels as $label) {
            if (\is_string($label)) {
                $clean[] = $label;
            }
        }
        try {
            $this->tigi->replaceChips($this->requireActorId(), $section, $clean);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('danger', $exception->getMessage());
        }
        $this->addFlash('success', 'Hazır sorular kaydedildi.');

        return $this->redirectToRoute('app_admin_tigi', ['bolum' => $section->value, 'sekme' => 'cipler']);
    }

    #[Route('/yonetim/tigi/ayarlar', name: 'app_admin_tigi_settings', methods: ['POST'])]
    public function settings(Request $request): Response
    {
        $this->assertCsrf($request, 'admin_tigi_settings');
        try {
            $this->tigi->saveSettings(
                $this->requireActorId(),
                $request->request->getBoolean('aktif'),
                $request->request->getString('karsilama'),
                $request->request->getString('bilinmeyen'),
                $request->request->getString('konu_disi'),
                $request->request->getString('kisisel'),
                $request->request->getBoolean('gizlenebilir'),
                $request->request->getBoolean('mobil_gizli'),
            );
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('danger', $exception->getMessage());
        }
        $this->addFlash('success', 'Tigi ayarları kaydedildi.');

        return $this->redirectToRoute('app_admin_tigi', ['sekme' => 'ayarlar']);
    }

    #[Route('/yonetim/tigi/whatsapp', name: 'app_admin_tigi_whatsapp', methods: ['POST'])]
    public function whatsapp(Request $request): Response
    {
        $this->assertCsrf($request, 'admin_tigi_whatsapp');
        try {
            $this->tigi->saveWhatsapp(
                $this->requireActorId(),
                $request->request->getString('numara'),
                $request->request->getBoolean('dugme'),
            );
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('danger', $exception->getMessage());
        }
        $this->addFlash('success', 'WhatsApp ayarları kaydedildi.');

        return $this->redirectToRoute('app_admin_tigi', ['sekme' => 'whatsapp']);
    }

    private function assertCsrf(Request $request, string $id): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken($id, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }
    }

    private function section(string $value): TigiSection
    {
        return TigiSection::tryFrom($value) ?? TigiSection::Genel;
    }

    private function channel(string $value): TigiChannel
    {
        return TigiChannel::tryFrom($value) ?? TigiChannel::Both;
    }

    private function triState(string $value): ?bool
    {
        return match ($value) {
            'aktif' => true,
            'pasif' => false,
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    private function keywords(string $raw): array
    {
        $parts = preg_split('/\r\n|\r|\n|,/', $raw) ?: [];
        $keywords = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ('' !== $part) {
                $keywords[] = $part;
            }
        }

        return $keywords;
    }

    /**
     * @return list<array{etiket: string, route: string}>
     */
    private function buttons(Request $request): array
    {
        $labels = $request->request->all('dugme_etiket');
        $routes = $request->request->all('dugme_route');
        $buttons = [];
        foreach ($labels as $index => $label) {
            $route = $routes[$index] ?? '';
            if (!\is_string($label) || !\is_string($route)) {
                continue;
            }
            if ('' === trim($label) && '' === trim($route)) {
                continue;
            }
            $buttons[] = ['etiket' => $label, 'route' => $route];
        }

        return $buttons;
    }
}
