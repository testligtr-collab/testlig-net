<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Exception\HeroSlideLayoutException;
use App\Homepage\HeroButtonTargetCatalog;
use App\Homepage\HeroImageCatalog;
use App\Homepage\HomepageView;
use App\Homepage\ResolvedHeroSlides;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Homepage\HeroSlideLayoutManager;
use App\Service\Homepage\HeroSlideLayoutResolver;
use App\Time\UtcInstant;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * SuperAdmin-only management screen for the public homepage hero slider.
 */
#[Route('/yonetim/bolum/vitrin')]
final class AdminHeroSliderController extends AdminBaseController
{
    private const CSRF_SAVE_ID = 'admin_hero_slider_save';
    private const CSRF_RESET_ID = 'admin_hero_slider_reset';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly HeroSlideLayoutResolver $resolver,
        private readonly HeroSlideLayoutManager $manager,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('', name: 'app_admin_hero_slider', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function index(): Response
    {
        return $this->renderIndex($this->resolver->resolve());
    }

    #[Route('', name: 'app_admin_hero_slider_save', methods: ['POST'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function save(Request $request): Response
    {
        $payload = $request->request->all();
        $this->requireCsrfTokenPresent($payload);
        if (!$this->isCsrfTokenValid(self::CSRF_SAVE_ID, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
        }

        $expectedVersionRaw = trim($request->request->getString('expected_version'));
        if (1 !== preg_match('/^\d{1,9}$/', $expectedVersionRaw)) {
            return $this->renderIndex(
                $this->resolver->resolve(),
                'Form sürüm bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'error',
            );
        }

        try {
            $result = $this->manager->save(
                $this->requireActorId(),
                (int) $expectedVersionRaw,
                $payload['slides'] ?? null,
            );
            $this->addFlash(
                'success',
                $result->changed
                    ? 'Hero vitrini kaydedildi ve ziyaretçilere uygulanıyor.'
                    : 'Hero vitrininde değişiklik yok.',
            );

            $redirect = $this->redirectToRoute('app_admin_hero_slider', [], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (HeroSlideLayoutException $e) {
            return $this->renderManagerError($e);
        }
    }

    #[Route('/sifirla', name: 'app_admin_hero_slider_reset', methods: ['POST'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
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
                $this->resolver->resolve(),
                'Form sürüm bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'error',
            );
        }

        try {
            $result = $this->manager->resetToDefault(
                $this->requireActorId(),
                (int) $expectedVersionRaw,
            );
            $this->addFlash(
                'success',
                $result->changed
                    ? 'Varsayılan Hero görünümüne dönüldü.'
                    : 'Zaten kod varsayılanı etkin; silinecek kayıt yok.',
            );

            $redirect = $this->redirectToRoute('app_admin_hero_slider', [], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (HeroSlideLayoutException $e) {
            return $this->renderManagerError($e);
        }
    }

    #[Route('/gorunum', name: 'app_admin_hero_slider_preview', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function preview(): Response
    {
        $resolved = $this->resolver->resolve();

        return $this->renderAdmin('admin/hero_slider/preview.html.twig', [
            'resolved' => $resolved,
            'view' => HomepageView::demo([], true),
            'hero_slides' => $resolved->slides,
            'updated_at_local' => null !== $resolved->updatedAt
                ? UtcInstant::formatForUser($resolved->updatedAt, 'Europe/Istanbul', 'd.m.Y H:i').' (Europe/Istanbul)'
                : null,
        ]);
    }

    private function renderManagerError(HeroSlideLayoutException $e): Response
    {
        if (HeroSlideLayoutException::REASON_UNAUTHORIZED === $e->reason()) {
            throw $this->createAccessDeniedException($e->getMessage());
        }
        if (HeroSlideLayoutException::REASON_CONFLICT === $e->reason()) {
            return $this->renderIndex(
                $this->resolver->resolve(),
                $e->getMessage(),
                Response::HTTP_CONFLICT,
                'warning',
            );
        }

        return $this->renderIndex(
            $this->resolver->resolve(),
            $e->getMessage(),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'error',
        );
    }

    private function renderIndex(
        ResolvedHeroSlides $resolved,
        ?string $errorMessage = null,
        int $status = Response::HTTP_OK,
        string $errorTone = 'error',
    ): Response {
        $formSlides = [];
        foreach ($resolved->slides as $slide) {
            $formSlides[] = [
                'title' => $slide->title,
                'lead' => $slide->lead,
                'image' => $slide->imageKey,
                'button_target' => $slide->buttonTargetKey ?? '',
                'button_label' => $slide->buttonLabelCustom ?? '',
            ];
        }
        if ([] === $formSlides) {
            $formSlides[] = [
                'title' => 'Öğrenmek için ihtiyacın olan her şey burada.',
                'lead' => 'Dersler, etkinlikler, testler ve sana özel öneriler tek bir öğrenme alanında.',
                'image' => HeroImageCatalog::KEY_WORLD_CLEAN,
                'button_target' => 'register',
                'button_label' => '',
            ];
        }

        return $this->renderAdmin('admin/hero_slider/index.html.twig', [
            'resolved' => $resolved,
            'form_slides' => $formSlides,
            'image_options' => HeroImageCatalog::all(),
            'target_options' => HeroButtonTargetCatalog::all(),
            'max_slides' => HeroSlideLayoutResolver::MAX_SLIDES,
            'error_message' => $errorMessage,
            'error_tone' => $errorTone,
            'csrf_save_id' => self::CSRF_SAVE_ID,
            'csrf_reset_id' => self::CSRF_RESET_ID,
            'updated_at_local' => null !== $resolved->updatedAt
                ? UtcInstant::formatForUser($resolved->updatedAt, 'Europe/Istanbul', 'd.m.Y H:i').' (Europe/Istanbul)'
                : null,
        ], new Response(status: $status));
    }
}
