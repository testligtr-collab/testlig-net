<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\BlogCategory;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\RequiresFeature;
use App\Repository\BlogCategoryRepository;
use App\Repository\BlogPostRepository;
use App\Service\Admin\AdminPagination;
use App\Service\Blog\BlogText;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Visitor-facing Blog routes (/blog and /blog/{slug}).
 * Completely isolated from News (/haberler) and strictly no-store so unpublished entries never persist in cache.
 */
#[RequiresFeature(FeatureFlag::News)]
final class BlogController extends AbstractController
{
    private const PAGE_SIZE = 12;

    public function __construct(
        private readonly BlogPostRepository $posts,
        private readonly BlogCategoryRepository $categories,
    ) {
    }

    #[Route('/blog', name: 'app_blog_index', methods: ['GET'], priority: 10)]
    public function index(Request $request): Response
    {
        $query = $request->query->all();

        $categorySlug = $this->scalarQueryParam($query, 'kategori');
        $selectedCategory = null;
        if ('' !== $categorySlug) {
            $normalizedSlug = mb_strtolower($categorySlug, 'UTF-8');
            if (1 !== preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $normalizedSlug)) {
                throw $this->createNotFoundException('Blog kategorisi bulunamadı.');
            }
            $selectedCategory = $this->categories->findOneBySlug($normalizedSlug);
            if (!$selectedCategory instanceof BlogCategory) {
                throw $this->createNotFoundException('Blog kategorisi bulunamadı.');
            }
        }

        $pageNumber = $this->positivePageParam($query, 'sayfa');
        $pageData = $this->posts->listPublicPage($pageNumber, self::PAGE_SIZE, $selectedCategory);

        $canonical = $selectedCategory instanceof BlogCategory
            ? $this->generateUrl('app_blog_index', ['kategori' => $selectedCategory->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL)
            : $this->generateUrl('app_blog_index', [], UrlGeneratorInterface::ABSOLUTE_URL);

        $response = $this->render('blog/index.html.twig', [
            'page' => $pageData,
            'categories' => $this->categories->findWithPublishedPosts(),
            'selected_category' => $selectedCategory,
            'active_category_slug' => $selectedCategory?->getSlug() ?? '',
            'canonical_url' => $canonical,
        ]);

        return $this->applyNoStore($response);
    }

    #[Route(
        '/blog/{slug}',
        name: 'app_blog_show',
        methods: ['GET'],
        requirements: ['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*'],
        priority: 10,
    )]
    public function show(string $slug): Response
    {
        $post = $this->posts->findPublishedBySlug($slug);
        if (null === $post) {
            throw $this->createNotFoundException('Blog yazısı bulunamadı.');
        }

        $canonical = $this->generateUrl('app_blog_show', ['slug' => $post->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL);

        $response = $this->render('blog/show.html.twig', [
            'post' => $post,
            'published_at_label' => null !== $post->getPublishedAt()
                ? BlogText::formatIstanbul($post->getPublishedAt())
                : '',
            'canonical_url' => $canonical,
            'structured_data' => [
                '@context' => 'https://schema.org',
                '@type' => 'BlogPosting',
                'headline' => mb_substr($post->getTitle(), 0, 110),
                'description' => $post->getSummary(),
                'datePublished' => $post->getPublishedAt()?->format(\DATE_ATOM),
                'mainEntityOfPage' => $canonical,
                'inLanguage' => 'tr',
                'articleSection' => $post->getCategory()?->getName(),
                'publisher' => ['@type' => 'Organization', 'name' => 'Testlig'],
            ],
        ]);

        return $this->applyNoStore($response);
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

    private function applyNoStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
