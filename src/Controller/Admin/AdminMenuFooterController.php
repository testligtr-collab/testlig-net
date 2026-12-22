<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Exception\MenuFooterLayoutException;
use App\Homepage\HomepageView;
use App\Navigation\MenuFooterCatalog;
use App\Navigation\ResolvedMenuFooterLayout;
use App\Repository\SitePageRepository;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Navigation\MenuFooterLayoutManager;
use App\Service\Navigation\MenuFooterLayoutResolver;
use App\Time\UtcInstant;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * SuperAdmin-only management screen for public top navigation and footer groups.
 */
#[Route('/yonetim/bolum/menu-footer')]
final class AdminMenuFooterController extends AdminBaseController
{
    private const CSRF_SAVE_ID = 'admin_menu_footer_save';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly MenuFooterLayoutResolver $resolver,
        private readonly MenuFooterLayoutManager $manager,
        private readonly ?SitePageRepository $pages = null,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('', name: 'app_admin_menu_footer', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function index(): Response
    {
        return $this->renderIndex($this->resolver->resolve());
    }

    #[Route('', name: 'app_admin_menu_footer_save', methods: ['POST'], priority: 10)]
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
                $payload['groups'] ?? null,
                $payload['visibility'] ?? null,
                $payload['about_page_id'] ?? null,
            );
            $this->addFlash(
                'success',
                $result->changed
                    ? 'Menü ve alt bilgi düzeni kaydedildi.'
                    : 'Menü ve alt bilgi düzeninde değişiklik yok.',
            );

            $redirect = $this->redirectToRoute('app_admin_menu_footer', [], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (MenuFooterLayoutException $e) {
            if (MenuFooterLayoutException::REASON_UNAUTHORIZED === $e->reason()) {
                throw $this->createAccessDeniedException($e->getMessage());
            }
            if (MenuFooterLayoutException::REASON_CONFLICT === $e->reason()) {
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

    #[Route('/gorunum', name: 'app_admin_menu_footer_preview', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function preview(): Response
    {
        $resolved = $this->resolver->resolve();

        return $this->renderAdmin('admin/menu_footer/preview.html.twig', [
            'resolved' => $resolved,
            'homepage_view' => HomepageView::demo([], true),
            'updated_at_local' => null !== $resolved->updatedAt
                ? UtcInstant::formatForUser($resolved->updatedAt, 'Europe/Istanbul', 'd.m.Y H:i').' (Europe/Istanbul)'
                : null,
        ]);
    }

    private function renderIndex(
        ResolvedMenuFooterLayout $resolved,
        ?string $errorMessage = null,
        int $status = Response::HTTP_OK,
        string $errorTone = 'error',
    ): Response {
        $pageOptions = [];
        $aboutInPublishedList = false;
        if (null !== $this->pages) {
            foreach ($this->pages->findPublishedPickerList() as $page) {
                $id = $page->getId()->toRfc4122();
                $pageOptions[] = [
                    'key' => MenuFooterCatalog::pageKey($page->getId()),
                    'id' => $id,
                    'title' => $page->getTitle(),
                    'slug' => $page->getSlug(),
                    'path' => '/sayfalar/'.$page->getSlug(),
                ];
                if ($id === $resolved->aboutPageId) {
                    $aboutInPublishedList = true;
                }
            }
        }

        return $this->renderAdmin('admin/menu_footer/index.html.twig', [
            'resolved' => $resolved,
            'fixed_chrome_areas' => MenuFooterCatalog::fixedChromeAreas(),
            'default_entries' => MenuFooterCatalog::defaultEntries(),
            'page_options' => $pageOptions,
            'about_in_published_list' => $aboutInPublishedList,
            'error_message' => $errorMessage,
            'error_tone' => $errorTone,
            'csrf_save_id' => self::CSRF_SAVE_ID,
            'updated_at_local' => null !== $resolved->updatedAt
                ? UtcInstant::formatForUser($resolved->updatedAt, 'Europe/Istanbul', 'd.m.Y H:i').' (Europe/Istanbul)'
                : null,
        ], new Response(status: $status));
    }
}
