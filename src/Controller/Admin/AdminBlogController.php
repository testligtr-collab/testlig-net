<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\BlogPost;
use App\Enum\BlogFailureReason;
use App\Enum\BlogPostStatus;
use App\Exception\BlogPostException;
use App\Repository\BlogCategoryRepository;
use App\Repository\BlogPostRepository;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\AdminPagination;
use App\Service\Blog\BlogPostManager;
use App\Service\Blog\BlogText;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[Route('/yonetim/blog')]
final class AdminBlogController extends AdminBaseController
{
    private const ID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';
    private const PAGE_SIZE = 15;

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly BlogPostManager $blog,
        private readonly BlogPostRepository $posts,
        private readonly BlogCategoryRepository $categories,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('', name: 'app_admin_blog', methods: ['GET'])]
    #[IsGranted(AdminPermission::ADMIN_NEWS_MANAGE)]
    public function index(Request $request): Response
    {
        $query = $request->query->all();

        $statusParam = $this->scalarQueryParam($query, 'durum');
        $statusFilter = null;
        if ('' !== $statusParam) {
            $statusFilter = BlogPostStatus::fromFilterParam($statusParam);
            if (null === $statusFilter) {
                throw $this->createNotFoundException('Geçersiz blog durumu filtresi.');
            }
        }

        $categoryParam = $this->scalarQueryParam($query, 'kategori');
        $categoryUuid = null;
        if ('' !== $categoryParam) {
            if (!Uuid::isValid($categoryParam)) {
                throw $this->createNotFoundException('Geçersiz blog kategori filtresi.');
            }
            $categoryUuid = Uuid::fromString($categoryParam);
            if (null === $this->categories->findOneById($categoryUuid)) {
                throw $this->createNotFoundException('Blog kategorisi bulunamadı.');
            }
        }

        $pageNumber = $this->positivePageParam($query, 'sayfa');
        $listPage = $this->posts->listAdminPage($pageNumber, self::PAGE_SIZE, $statusFilter, $categoryUuid);

        return $this->renderAdmin('admin/blog/index.html.twig', [
            'page' => $listPage,
            'categories' => $this->categories->findAllOrdered(),
            'active_status' => $statusParam,
            'active_category' => $categoryParam,
            'has_active_filters' => '' !== $statusParam || '' !== $categoryParam,
        ]);
    }

    #[Route('/kategoriler', name: 'app_admin_blog_category_create', methods: ['POST'])]
    #[IsGranted(AdminPermission::ADMIN_NEWS_MANAGE)]
    public function createCategory(Request $request): Response
    {
        $this->assertCsrf($request, 'blog_category');
        try {
            $this->blog->createCategory($this->requireActorUser(), $request->request->getString('name'));
            $this->addFlash('success', 'Blog kategorisi kaydedildi.');
        } catch (BlogPostException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        $redirect = $this->redirectToRoute('app_admin_blog', [], Response::HTTP_SEE_OTHER);
        $this->applyNoStore($redirect);

        return $redirect;
    }

    #[Route('/yeni', name: 'app_admin_blog_new', methods: ['GET'])]
    #[IsGranted(AdminPermission::ADMIN_NEWS_MANAGE)]
    public function new(): Response
    {
        return $this->renderForm(
            post: null,
            title: '',
            summary: '',
            body: '',
            categoryId: '',
            createToken: Uuid::v7()->toRfc4122(),
        );
    }

    #[Route('', name: 'app_admin_blog_create', methods: ['POST'])]
    #[IsGranted(AdminPermission::ADMIN_NEWS_MANAGE)]
    public function create(Request $request): Response
    {
        $this->assertCsrf($request, 'blog_post_create');
        $title = $request->request->getString('title');
        $summary = $request->request->getString('summary');
        $body = $request->request->getString('body');
        $categoryId = $request->request->getString('category_id');
        $createToken = trim($request->request->getString('create_token'));

        try {
            $post = $this->blog->createDraft(
                $this->requireActorUser(),
                $title,
                $summary,
                $body,
                $this->categoryUuid($categoryId),
                '' !== $createToken ? $createToken : null,
            );
            $this->addFlash('success', 'Blog yazısı taslak olarak kaydedildi.');

            $redirect = $this->redirectToRoute('app_admin_blog_show', [
                'id' => $post->getId()->toRfc4122(),
            ], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (BlogPostException $e) {
            if (BlogFailureReason::Unauthorized === $e->getReason()) {
                throw $this->createAccessDeniedException($e->getMessage());
            }

            $status = BlogFailureReason::Conflict === $e->getReason()
                ? Response::HTTP_CONFLICT
                : Response::HTTP_UNPROCESSABLE_ENTITY;

            $preservedToken = (BlogFailureReason::Conflict !== $e->getReason() && Uuid::isValid($createToken))
                ? Uuid::fromString($createToken)->toRfc4122()
                : Uuid::v7()->toRfc4122();

            return $this->renderForm(
                post: null,
                title: $title,
                summary: $summary,
                body: $body,
                categoryId: $this->safeCategoryId($categoryId),
                createToken: $preservedToken,
                errorMessage: $e->getMessage(),
                status: $status,
            );
        }
    }

    #[Route('/{id}', name: 'app_admin_blog_show', methods: ['GET'], requirements: ['id' => self::ID])]
    #[IsGranted(AdminPermission::ADMIN_NEWS_MANAGE)]
    public function show(string $id): Response
    {
        return $this->renderShow($this->post($id));
    }

    #[Route('/{id}/duzenle', name: 'app_admin_blog_edit', methods: ['GET'], requirements: ['id' => self::ID])]
    #[IsGranted(AdminPermission::ADMIN_NEWS_MANAGE)]
    public function edit(string $id): Response
    {
        $post = $this->post($id);
        if (!$post->getStatus()->canEdit()) {
            throw $this->createNotFoundException('Yayındaki blog yazısı doğrudan düzenlenemez; önce yayından kaldırın.');
        }

        return $this->renderForm(
            post: $post,
            title: $post->getTitle(),
            summary: $post->getSummary(),
            body: $post->getBody(),
            categoryId: $post->getCategory()?->getId()->toRfc4122() ?? '',
        );
    }

    #[Route('/{id}', name: 'app_admin_blog_update', methods: ['POST'], requirements: ['id' => self::ID])]
    #[IsGranted(AdminPermission::ADMIN_NEWS_MANAGE)]
    public function update(Request $request, string $id): Response
    {
        $this->assertCsrf($request, 'blog_post_update_'.$id);
        $post = $this->post($id);
        $title = $request->request->getString('title');
        $summary = $request->request->getString('summary');
        $body = $request->request->getString('body');
        $categoryId = $request->request->getString('category_id');

        [$expectedVersion, $expectedStatus, $metaError] = $this->parseConcurrencyFields($request);
        if (null !== $metaError || null === $expectedVersion || null === $expectedStatus) {
            return $this->renderForm(
                post: $post,
                title: $title,
                summary: $summary,
                body: $body,
                categoryId: $this->safeCategoryId($categoryId),
                errorMessage: $metaError ?? 'Form sürüm bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.',
                status: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        try {
            $this->blog->updateEditorial(
                $this->requireActorUser(),
                $post->getId(),
                $title,
                $summary,
                $body,
                $this->categoryUuid($categoryId),
                $expectedVersion,
                $expectedStatus,
            );
            $this->addFlash('success', 'Blog yazısı güncellendi.');

            $redirect = $this->redirectToRoute('app_admin_blog_show', ['id' => $id], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (BlogPostException $e) {
            if (BlogFailureReason::Unauthorized === $e->getReason()) {
                throw $this->createAccessDeniedException($e->getMessage());
            }
            if (BlogFailureReason::Conflict === $e->getReason()) {
                return $this->renderShow($this->post($id), $e->getMessage(), Response::HTTP_CONFLICT);
            }
            if (\in_array($e->getReason(), [BlogFailureReason::InvalidInput, BlogFailureReason::NotFound], true)) {
                return $this->renderForm(
                    post: $this->post($id),
                    title: $title,
                    summary: $summary,
                    body: $body,
                    categoryId: $this->safeCategoryId($categoryId),
                    errorMessage: $e->getMessage(),
                    status: Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            return $this->renderShow($this->post($id), $e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    #[Route('/{id}/gorunum', name: 'app_admin_blog_preview', methods: ['GET'], requirements: ['id' => self::ID])]
    #[IsGranted(AdminPermission::ADMIN_NEWS_MANAGE)]
    public function preview(string $id): Response
    {
        $post = $this->post($id);

        return $this->renderAdmin('admin/blog/preview.html.twig', [
            'post' => $post,
            'published_at_label' => null !== $post->getPublishedAt()
                ? BlogText::formatIstanbul($post->getPublishedAt())
                : 'Önizleme',
        ]);
    }

    #[Route('/{id}/yayimla', name: 'app_admin_blog_publish', methods: ['POST'], requirements: ['id' => self::ID])]
    #[IsGranted(AdminPermission::ADMIN_NEWS_MANAGE)]
    public function publish(Request $request, string $id): Response
    {
        $this->assertCsrf($request, 'blog_post_publish_'.$id);
        $post = $this->post($id);

        [$expectedVersion, $expectedStatus, $metaError] = $this->parseConcurrencyFields($request);
        if (null !== $metaError || null === $expectedVersion || null === $expectedStatus) {
            return $this->renderShow($post, $metaError ?? 'Form sürüm bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->blog->publish(
                $this->requireActorUser(),
                $post->getId(),
                $expectedVersion,
                $expectedStatus,
            );
            $this->addFlash('success', 'Blog yazısı yayımlandı.');

            $redirect = $this->redirectToRoute('app_admin_blog_show', ['id' => $id], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (BlogPostException $e) {
            if (\in_array($e->getReason(), [BlogFailureReason::SeparationOfDuties, BlogFailureReason::Unauthorized], true)) {
                throw $this->createAccessDeniedException($e->getMessage());
            }
            if (BlogFailureReason::NotFound === $e->getReason()) {
                throw $this->createNotFoundException($e->getMessage());
            }
            $status = BlogFailureReason::Conflict === $e->getReason()
                ? Response::HTTP_CONFLICT
                : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->renderShow($this->post($id), $e->getMessage(), $status);
        }
    }

    #[Route('/{id}/kaldir', name: 'app_admin_blog_unpublish', methods: ['POST'], requirements: ['id' => self::ID])]
    #[IsGranted(AdminPermission::ADMIN_NEWS_MANAGE)]
    public function unpublish(Request $request, string $id): Response
    {
        $this->assertCsrf($request, 'blog_post_unpublish_'.$id);
        $post = $this->post($id);

        [$expectedVersion, $expectedStatus, $metaError] = $this->parseConcurrencyFields($request);
        if (null !== $metaError || null === $expectedVersion || null === $expectedStatus) {
            return $this->renderShow($post, $metaError ?? 'Form sürüm bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->blog->unpublish(
                $this->requireActorUser(),
                $post->getId(),
                $expectedVersion,
                $expectedStatus,
            );
            $this->addFlash('success', 'Blog yazısı yayından kaldırıldı.');

            $redirect = $this->redirectToRoute('app_admin_blog_show', ['id' => $id], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (BlogPostException $e) {
            if (BlogFailureReason::Unauthorized === $e->getReason()) {
                throw $this->createAccessDeniedException($e->getMessage());
            }
            if (BlogFailureReason::NotFound === $e->getReason()) {
                throw $this->createNotFoundException($e->getMessage());
            }
            $status = BlogFailureReason::Conflict === $e->getReason()
                ? Response::HTTP_CONFLICT
                : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->renderShow($this->post($id), $e->getMessage(), $status);
        }
    }

    private function post(string $id): BlogPost
    {
        if (!Uuid::isValid($id)) {
            throw $this->createNotFoundException();
        }
        $post = $this->posts->findOneById(Uuid::fromString($id));
        if (!$post instanceof BlogPost) {
            throw $this->createNotFoundException();
        }

        return $post;
    }

    private function categoryUuid(string $raw): ?Uuid
    {
        $trimmed = trim($raw);
        if ('' === $trimmed) {
            return null;
        }
        if (!Uuid::isValid($trimmed)) {
            throw BlogPostException::invalidInput('Seçilen blog kategorisi geçersiz.');
        }

        return Uuid::fromString($trimmed);
    }

    private function safeCategoryId(string $raw): string
    {
        $trimmed = trim($raw);
        if ('' === $trimmed || !Uuid::isValid($trimmed)) {
            return '';
        }
        $category = $this->categories->findOneById(Uuid::fromString($trimmed));

        return null === $category ? '' : $trimmed;
    }

    private function assertCsrf(Request $request, string $tokenId): void
    {
        $this->requireCsrfTokenPresent($request->request->all());
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
        }
    }

    /**
     * @return array{0: int|null, 1: BlogPostStatus|null, 2: string|null}
     */
    private function parseConcurrencyFields(Request $request): array
    {
        $expectedVersionRaw = trim($request->request->getString('expected_version'));
        $expectedStatusRaw = trim($request->request->getString('expected_status'));

        if (1 !== preg_match('/^\d+$/', $expectedVersionRaw)) {
            return [null, null, 'Form sürüm bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.'];
        }
        $expectedStatus = BlogPostStatus::tryFrom($expectedStatusRaw);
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

    private function renderForm(
        ?BlogPost $post,
        string $title,
        string $summary,
        string $body,
        string $categoryId,
        string $createToken = '',
        ?string $errorMessage = null,
        int $status = Response::HTTP_OK,
    ): Response {
        return $this->renderAdmin('admin/blog/form.html.twig', [
            'post' => $post,
            'categories' => $this->categories->findAllOrdered(),
            'title_value' => $title,
            'summary_value' => $summary,
            'body_value' => $body,
            'category_id' => $categoryId,
            'create_token' => $createToken,
            'error_message' => $errorMessage,
            'title_min' => BlogText::TITLE_MIN,
            'title_max' => BlogText::TITLE_MAX,
            'summary_min' => BlogText::SUMMARY_MIN,
            'summary_max' => BlogText::SUMMARY_MAX,
            'body_min' => BlogText::BODY_MIN,
            'body_max' => BlogText::BODY_MAX,
        ], new Response(status: $status));
    }

    private function renderShow(BlogPost $post, ?string $errorMessage = null, int $status = Response::HTTP_OK): Response
    {
        $actor = $this->requireActorUser();
        $blocksPublish = $post->blocksPublishBy($actor);
        $hasCategory = null !== $post->getCategory();

        return $this->renderAdmin('admin/blog/show.html.twig', [
            'post' => $post,
            'blocks_self_publish' => $blocksPublish,
            'has_category' => $hasCategory,
            'can_publish' => $post->getStatus()->canPublish() && !$blocksPublish && $hasCategory,
            'error_message' => $errorMessage,
            'created_at_local' => BlogText::formatIstanbul($post->getCreatedAt()),
            'updated_at_local' => BlogText::formatIstanbul($post->getUpdatedAt()),
            'published_at_local' => null !== $post->getPublishedAt() ? BlogText::formatIstanbul($post->getPublishedAt()) : null,
            'unpublished_at_local' => null !== $post->getUnpublishedAt() ? BlogText::formatIstanbul($post->getUnpublishedAt()) : null,
        ], new Response(status: $status));
    }
}
