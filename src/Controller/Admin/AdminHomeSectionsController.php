<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Exception\HomepageSectionLayoutException;
use App\Homepage\HomepageSectionCatalog;
use App\Homepage\HomepageView;
use App\Homepage\ResolvedHomepageSections;
use App\Repository\NewsArticleRepository;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Homepage\HeroSlideLayoutResolver;
use App\Service\Homepage\HomepageSectionLayoutManager;
use App\Service\Homepage\HomepageSectionLayoutResolver;
use App\Service\PublicCatalogQuery;
use App\Time\UtcInstant;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * SuperAdmin-only management screen for public homepage section order and visibility.
 */
#[Route('/yonetim/bolum/ana-sayfa')]
final class AdminHomeSectionsController extends AdminBaseController
{
    private const CSRF_SAVE_ID = 'admin_home_sections_save';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly HomepageSectionLayoutResolver $resolver,
        private readonly HomepageSectionLayoutManager $manager,
        private readonly NewsArticleRepository $articles,
        private readonly PublicCatalogQuery $catalog,
        private readonly ?HeroSlideLayoutResolver $heroSlides = null,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('', name: 'app_admin_home_sections', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function index(): Response
    {
        return $this->renderIndex($this->resolver->resolve());
    }

    #[Route('', name: 'app_admin_home_sections_save', methods: ['POST'], priority: 10)]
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
                $payload['order'] ?? null,
                $payload['visibility'] ?? null,
            );
            $this->addFlash(
                'success',
                $result->changed
                    ? 'Ana sayfa bölüm düzeni kaydedildi.'
                    : 'Ana sayfa bölüm düzeninde değişiklik yok.',
            );

            $redirect = $this->redirectToRoute('app_admin_home_sections', [], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (HomepageSectionLayoutException $e) {
            if (HomepageSectionLayoutException::REASON_UNAUTHORIZED === $e->reason()) {
                throw $this->createAccessDeniedException($e->getMessage());
            }
            if (HomepageSectionLayoutException::REASON_CONFLICT === $e->reason()) {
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
    }

    #[Route('/gorunum', name: 'app_admin_home_sections_preview', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function preview(): Response
    {
        $resolved = $this->resolver->resolve();

        return $this->renderAdmin('admin/home_sections/preview.html.twig', [
            'resolved' => $resolved,
            'view' => HomepageView::demo($this->catalog->gradesWithContent(), true),
            'news_items' => $this->articles->findPublished(3),
            'homepage_sections' => $resolved->visibleSections,
            'hero_slides' => null !== $this->heroSlides ? $this->heroSlides->resolve()->slides : [],
            'updated_at_local' => null !== $resolved->updatedAt
                ? UtcInstant::formatForUser($resolved->updatedAt, 'Europe/Istanbul', 'd.m.Y H:i').' (Europe/Istanbul)'
                : null,
        ]);
    }

    private function renderIndex(
        ResolvedHomepageSections $resolved,
        ?string $errorMessage = null,
        int $status = Response::HTTP_OK,
        string $errorTone = 'error',
    ): Response {
        $reorderableKeys = [];
        foreach ($resolved->sections as $section) {
            if ($section->canReorder) {
                $reorderableKeys[] = $section->key;
            }
        }

        return $this->renderAdmin('admin/home_sections/index.html.twig', [
            'resolved' => $resolved,
            'fixed_chrome_areas' => HomepageSectionCatalog::fixedChromeAreas(),
            'default_entries' => HomepageSectionCatalog::defaultEntries(),
            'first_reorderable_key' => $reorderableKeys[0] ?? null,
            'last_reorderable_key' => $reorderableKeys[\count($reorderableKeys) - 1] ?? null,
            'error_message' => $errorMessage,
            'error_tone' => $errorTone,
            'csrf_save_id' => self::CSRF_SAVE_ID,
            'updated_at_local' => null !== $resolved->updatedAt
                ? UtcInstant::formatForUser($resolved->updatedAt, 'Europe/Istanbul', 'd.m.Y H:i').' (Europe/Istanbul)'
                : null,
        ], new Response(status: $status));
    }
}
