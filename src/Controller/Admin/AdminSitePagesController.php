<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\SitePage;
use App\Enum\SitePageFailureReason;
use App\Enum\SitePageStatus;
use App\Exception\SitePageException;
use App\Legal\LegalTextCatalog;
use App\Repository\SitePageRepository;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\AdminPagination;
use App\Service\SitePage\SitePageManager;
use App\Service\SitePage\SitePageText;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

/**
 * SuperAdmin-only management for general site pages (M29-cms).
 *
 * Every route sits behind the active verified SuperAdmin gate
 * (ADMIN_SECTION_ENTRY); writes are CSRF-protected POSTs with PRG redirects.
 */
#[Route('/yonetim/bolum/sayfalar')]
final class AdminSitePagesController extends AdminBaseController
{
    private const ID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';
    private const PAGE_SIZE = 15;

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly SitePageManager $manager,
        private readonly SitePageRepository $pages,
        private readonly Environment $twig,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('', name: 'app_admin_pages', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function index(Request $request): Response
    {
        $query = $request->query->all();

        $statusParam = $this->scalarQueryParam($query, 'durum');
        $statusFilter = null;
        if ('' !== $statusParam) {
            $statusFilter = SitePageStatus::fromFilterParam($statusParam);
            if (null === $statusFilter) {
                throw $this->createNotFoundException('Geçersiz sayfa durumu filtresi.');
            }
        }

        $pageNumber = $this->positivePageParam($query, 'sayfa');
        $listPage = $this->pages->listAdminPage($pageNumber, self::PAGE_SIZE, $statusFilter);

        $legalTexts = [];
        foreach (LegalTextCatalog::all() as $key => $item) {
            $slug = LegalTextCatalog::slugFor($key);
            $existing = $this->pages->findOneBySlug($slug);
            $legalTexts[] = [
                'key' => $key,
                'title' => $item['title'],
                'route' => $item['route'],
                'page_id' => null !== $existing ? $existing->getId()->toRfc4122() : null,
                'status' => null !== $existing ? $existing->getStatus()->labelTr() : null,
            ];
        }

        return $this->renderAdmin('admin/pages/index.html.twig', [
            'legal_texts' => $legalTexts,
            'page' => $listPage,
            'active_status' => $statusParam,
            'has_active_filters' => '' !== $statusParam,
        ]);
    }

    #[Route('/yeni', name: 'app_admin_pages_new', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function new(Request $request): Response
    {
        $legalKey = $request->query->getString('hukuki');
        $legal = '' !== $legalKey ? LegalTextCatalog::find($legalKey) : null;
        if ('' !== $legalKey && null === $legal) {
            throw $this->createNotFoundException('Bilinmeyen hukuki metin.');
        }

        return $this->renderForm(
            page: null,
            title: null !== $legal ? $legal['title'] : '',
            slug: null !== $legal ? LegalTextCatalog::slugFor($legalKey) : '',
            summary: null !== $legal ? 'Testlig '.$legal['title'].' metni.' : '',
            body: null !== $legal ? $this->legalTemplateText($legal['template']) : '',
            createToken: Uuid::v7()->toRfc4122(),
            seoTitle: '',
            seoDescription: '',
            ogTitle: '',
            ogDescription: '',
        );
    }

    #[Route('', name: 'app_admin_pages_create', methods: ['POST'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function create(Request $request): Response
    {
        $this->assertCsrf($request, 'site_page_create');
        $title = $request->request->getString('title');
        $slug = $request->request->getString('slug');
        $summary = $request->request->getString('summary');
        $body = $request->request->getString('body');
        $seoTitle = $request->request->getString('seo_title');
        $seoDescription = $request->request->getString('seo_description');
        $ogTitle = $request->request->getString('og_title');
        $ogDescription = $request->request->getString('og_description');
        $createToken = trim($request->request->getString('create_token'));

        try {
            $page = $this->manager->createDraft(
                $this->requireActorUser(),
                $title,
                $slug,
                $summary,
                $body,
                '' !== $createToken ? $createToken : null,
                $seoTitle,
                $seoDescription,
                $ogTitle,
                $ogDescription,
            );
            $this->addFlash('success', 'Sayfa taslak olarak kaydedildi.');

            $redirect = $this->redirectToRoute('app_admin_pages_show', [
                'id' => $page->getId()->toRfc4122(),
            ], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (SitePageException $e) {
            if (SitePageFailureReason::Unauthorized === $e->getReason()) {
                throw $this->createAccessDeniedException($e->getMessage());
            }

            $status = SitePageFailureReason::Conflict === $e->getReason()
                ? Response::HTTP_CONFLICT
                : Response::HTTP_UNPROCESSABLE_ENTITY;

            $preservedToken = (SitePageFailureReason::Conflict !== $e->getReason() && Uuid::isValid($createToken))
                ? Uuid::fromString($createToken)->toRfc4122()
                : Uuid::v7()->toRfc4122();

            return $this->renderForm(
                page: null,
                title: $title,
                slug: $slug,
                summary: $summary,
                body: $body,
                createToken: $preservedToken,
                errorMessage: $e->getMessage(),
                status: $status,
                seoTitle: $seoTitle,
                seoDescription: $seoDescription,
                ogTitle: $ogTitle,
                ogDescription: $ogDescription,
            );
        }
    }

    #[Route('/{id}', name: 'app_admin_pages_show', methods: ['GET'], requirements: ['id' => self::ID], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function show(string $id): Response
    {
        return $this->renderShow($this->page($id));
    }

    #[Route('/{id}/duzenle', name: 'app_admin_pages_edit', methods: ['GET'], requirements: ['id' => self::ID], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function edit(string $id): Response
    {
        $page = $this->page($id);
        if (!$page->getStatus()->canEdit()) {
            throw $this->createNotFoundException('Yayındaki sayfa doğrudan düzenlenemez; önce yayından kaldırın.');
        }

        return $this->renderForm(
            page: $page,
            title: $page->getTitle(),
            slug: $page->getSlug(),
            summary: $page->getSummary(),
            body: $page->getBody(),
            seoTitle: $page->getSeoTitle() ?? '',
            seoDescription: $page->getSeoDescription() ?? '',
            ogTitle: $page->getOgTitle() ?? '',
            ogDescription: $page->getOgDescription() ?? '',
        );
    }

    #[Route('/{id}', name: 'app_admin_pages_update', methods: ['POST'], requirements: ['id' => self::ID], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function update(Request $request, string $id): Response
    {
        $this->assertCsrf($request, 'site_page_update_'.$id);
        $page = $this->page($id);
        $title = $request->request->getString('title');
        $slug = $request->request->getString('slug');
        $summary = $request->request->getString('summary');
        $body = $request->request->getString('body');
        // SEO fields that were not submitted at all (older form clients) must not
        // clear the stored values; a submitted field applies as-is, empty included.
        $payload = $request->request->all();
        $seoFields = null;
        if (\array_key_exists('seo_title', $payload) || \array_key_exists('seo_description', $payload) || \array_key_exists('og_title', $payload) || \array_key_exists('og_description', $payload)) {
            $seoFields = [];
            if (\array_key_exists('seo_title', $payload) || \array_key_exists('seo_description', $payload)) {
                $seoFields['seo_title'] = $request->request->getString('seo_title');
                $seoFields['seo_description'] = $request->request->getString('seo_description');
            }
            if (\array_key_exists('og_title', $payload) || \array_key_exists('og_description', $payload)) {
                $seoFields['og_title'] = $request->request->getString('og_title');
                $seoFields['og_description'] = $request->request->getString('og_description');
            }
        }

        [$expectedVersion, $expectedStatus, $metaError] = $this->parseConcurrencyFields($request);
        if (null !== $metaError || null === $expectedVersion || null === $expectedStatus) {
            return $this->renderForm(
                page: $page,
                title: $title,
                slug: $slug,
                summary: $summary,
                body: $body,
                errorMessage: $metaError ?? 'Form sürüm bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.',
                status: Response::HTTP_UNPROCESSABLE_ENTITY,
                seoTitle: $seoFields['seo_title'] ?? $page->getSeoTitle() ?? '',
                seoDescription: $seoFields['seo_description'] ?? $page->getSeoDescription() ?? '',
                ogTitle: $seoFields['og_title'] ?? $page->getOgTitle() ?? '',
                ogDescription: $seoFields['og_description'] ?? $page->getOgDescription() ?? '',
            );
        }

        try {
            $this->manager->update(
                $this->requireActorUser(),
                $page->getId(),
                $title,
                $slug,
                $summary,
                $body,
                $expectedVersion,
                $expectedStatus,
                $seoFields,
            );
            $this->addFlash('success', 'Sayfa güncellendi.');

            $redirect = $this->redirectToRoute('app_admin_pages_show', ['id' => $id], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (SitePageException $e) {
            if (SitePageFailureReason::Unauthorized === $e->getReason()) {
                throw $this->createAccessDeniedException($e->getMessage());
            }
            if (SitePageFailureReason::Conflict === $e->getReason()) {
                return $this->renderShow($this->page($id), $e->getMessage(), Response::HTTP_CONFLICT);
            }
            if (SitePageFailureReason::InvalidInput === $e->getReason()) {
                return $this->renderForm(
                    page: $this->page($id),
                    title: $title,
                    slug: $slug,
                    summary: $summary,
                    body: $body,
                    errorMessage: $e->getMessage(),
                    status: Response::HTTP_UNPROCESSABLE_ENTITY,
                    seoTitle: $seoFields['seo_title'] ?? $page->getSeoTitle() ?? '',
                    seoDescription: $seoFields['seo_description'] ?? $page->getSeoDescription() ?? '',
                    ogTitle: $seoFields['og_title'] ?? $page->getOgTitle() ?? '',
                    ogDescription: $seoFields['og_description'] ?? $page->getOgDescription() ?? '',
                );
            }

            return $this->renderShow($this->page($id), $e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    #[Route('/{id}/gorunum', name: 'app_admin_pages_preview', methods: ['GET'], requirements: ['id' => self::ID], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function preview(string $id): Response
    {
        $page = $this->page($id);

        return $this->renderAdmin('admin/pages/preview.html.twig', [
            'page' => $page,
            'published_at_label' => null !== $page->getPublishedAt()
                ? SitePageText::formatIstanbul($page->getPublishedAt())
                : 'Önizleme',
        ]);
    }

    #[Route('/{id}/yayimla', name: 'app_admin_pages_publish', methods: ['POST'], requirements: ['id' => self::ID], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function publish(Request $request, string $id): Response
    {
        $this->assertCsrf($request, 'site_page_publish_'.$id);
        $page = $this->page($id);

        [$expectedVersion, $expectedStatus, $metaError] = $this->parseConcurrencyFields($request);
        if (null !== $metaError || null === $expectedVersion || null === $expectedStatus) {
            return $this->renderShow($page, $metaError ?? 'Form sürüm bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->manager->publish(
                $this->requireActorUser(),
                $page->getId(),
                $expectedVersion,
                $expectedStatus,
            );
            $this->addFlash('success', 'Sayfa yayımlandı.');

            $redirect = $this->redirectToRoute('app_admin_pages_show', ['id' => $id], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (SitePageException $e) {
            if (SitePageFailureReason::Unauthorized === $e->getReason()) {
                throw $this->createAccessDeniedException($e->getMessage());
            }
            if (SitePageFailureReason::NotFound === $e->getReason()) {
                throw $this->createNotFoundException($e->getMessage());
            }
            $status = SitePageFailureReason::Conflict === $e->getReason()
                ? Response::HTTP_CONFLICT
                : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->renderShow($this->page($id), $e->getMessage(), $status);
        }
    }

    #[Route('/{id}/kaldir', name: 'app_admin_pages_unpublish', methods: ['POST'], requirements: ['id' => self::ID], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function unpublish(Request $request, string $id): Response
    {
        $this->assertCsrf($request, 'site_page_unpublish_'.$id);
        $page = $this->page($id);

        [$expectedVersion, $expectedStatus, $metaError] = $this->parseConcurrencyFields($request);
        if (null !== $metaError || null === $expectedVersion || null === $expectedStatus) {
            return $this->renderShow($page, $metaError ?? 'Form sürüm bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->manager->unpublish(
                $this->requireActorUser(),
                $page->getId(),
                $expectedVersion,
                $expectedStatus,
            );
            $this->addFlash('success', 'Sayfa yayından kaldırıldı.');

            $redirect = $this->redirectToRoute('app_admin_pages_show', ['id' => $id], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (SitePageException $e) {
            if (SitePageFailureReason::Unauthorized === $e->getReason()) {
                throw $this->createAccessDeniedException($e->getMessage());
            }
            if (SitePageFailureReason::NotFound === $e->getReason()) {
                throw $this->createNotFoundException($e->getMessage());
            }
            $status = SitePageFailureReason::Conflict === $e->getReason()
                ? Response::HTTP_CONFLICT
                : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->renderShow($this->page($id), $e->getMessage(), $status);
        }
    }

    private function page(string $id): SitePage
    {
        if (!Uuid::isValid($id)) {
            throw $this->createNotFoundException();
        }
        $page = $this->pages->findOneById(Uuid::fromString($id));
        if (!$page instanceof SitePage) {
            throw $this->createNotFoundException();
        }

        return $page;
    }

    private function assertCsrf(Request $request, string $tokenId): void
    {
        $this->requireCsrfTokenPresent($request->request->all());
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
        }
    }

    /**
     * @return array{0: int|null, 1: SitePageStatus|null, 2: string|null}
     */
    private function parseConcurrencyFields(Request $request): array
    {
        $expectedVersionRaw = trim($request->request->getString('expected_version'));
        $expectedStatusRaw = trim($request->request->getString('expected_status'));

        if (1 !== preg_match('/^\d+$/', $expectedVersionRaw)) {
            return [null, null, 'Form sürüm bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.'];
        }
        $expectedStatus = SitePageStatus::tryFrom($expectedStatusRaw);
        if (null === $expectedStatus) {
            return [null, null, 'Form durum bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.'];
        }

        return [(int) $expectedVersionRaw, $expectedStatus, null];
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private function scalarQueryParam(array $query, string $key): string
    {
        if (!\array_key_exists($key, $query)) {
            return '';
        }
        $value = $query[$key];
        if (!\is_string($value)) {
            throw $this->createNotFoundException('Geçersiz sorgu parametresi.');
        }

        return trim($value);
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private function positivePageParam(array $query, string $key): int
    {
        $raw = $this->scalarQueryParam($query, $key);
        if ('' === $raw) {
            return 1;
        }
        if (1 !== preg_match('/^[1-9]\d{0,5}$/', $raw)) {
            throw $this->createNotFoundException('Geçersiz sayfa numarası.');
        }

        return AdminPagination::normalizePage((int) $raw);
    }

    /**
     * Turns the legal page template in code into plain paragraphs, as a starting draft.
     */
    private function legalTemplateText(string $template): string
    {
        $html = $this->twig->load($template)->renderBlock('legal_body', []);
        $html = (string) preg_replace('~</(p|h2|h3|li)>~i', "\n\n", $html);
        $text = html_entity_decode(strip_tags($html), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $lines = array_map('trim', explode("\n", $text));
        $text = (string) preg_replace("~\n{3,}~", "\n\n", implode("\n", $lines));

        return trim($text);
    }

    private function renderForm(
        ?SitePage $page,
        string $title,
        string $slug,
        string $summary,
        string $body,
        string $createToken = '',
        ?string $errorMessage = null,
        int $status = Response::HTTP_OK,
        string $seoTitle = '',
        string $seoDescription = '',
        string $ogTitle = '',
        string $ogDescription = '',
    ): Response {
        return $this->renderAdmin('admin/pages/form.html.twig', [
            'page' => $page,
            'title_value' => $title,
            'slug_value' => $slug,
            'summary_value' => $summary,
            'body_value' => $body,
            'seo_title_value' => $seoTitle,
            'seo_description_value' => $seoDescription,
            'og_title_value' => $ogTitle,
            'og_description_value' => $ogDescription,
            'seo_title_max' => SitePageText::SEO_TITLE_MAX,
            'seo_description_max' => SitePageText::SEO_DESCRIPTION_MAX,
            'og_title_max' => SitePageText::OG_TITLE_MAX,
            'og_description_max' => SitePageText::OG_DESCRIPTION_MAX,
            'create_token' => $createToken,
            'error_message' => $errorMessage,
            'slug_locked' => null !== $page && $page->slugLocked(),
            'title_min' => SitePageText::TITLE_MIN,
            'title_max' => SitePageText::TITLE_MAX,
            'summary_min' => SitePageText::SUMMARY_MIN,
            'summary_max' => SitePageText::SUMMARY_MAX,
            'body_min' => SitePageText::BODY_MIN,
            'body_max' => SitePageText::BODY_MAX,
            'slug_min' => SitePageText::SLUG_MIN,
            'slug_max' => SitePageText::SLUG_MAX,
        ], new Response(status: $status));
    }

    private function renderShow(SitePage $page, ?string $errorMessage = null, int $status = Response::HTTP_OK): Response
    {
        return $this->renderAdmin('admin/pages/show.html.twig', [
            'page' => $page,
            'error_message' => $errorMessage,
            'created_at_local' => SitePageText::formatIstanbul($page->getCreatedAt()),
            'updated_at_local' => SitePageText::formatIstanbul($page->getUpdatedAt()),
            'published_at_local' => null !== $page->getPublishedAt() ? SitePageText::formatIstanbul($page->getPublishedAt()) : null,
            'unpublished_at_local' => null !== $page->getUnpublishedAt() ? SitePageText::formatIstanbul($page->getUnpublishedAt()) : null,
        ], new Response(status: $status));
    }
}
