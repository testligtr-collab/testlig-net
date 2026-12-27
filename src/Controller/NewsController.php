<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\NewsCategory;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\RequiresFeature;
use App\Repository\NewsArticleRepository;
use App\Repository\NewsCategoryRepository;
use App\Seo\ContentSeoResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[RequiresFeature(FeatureFlag::News)]
final class NewsController extends AbstractController
{
    private const PAGE_SIZE = 12;

    public function __construct(
        private readonly NewsArticleRepository $articles,
        private readonly NewsCategoryRepository $categories,
        private readonly ContentSeoResolver $seo,
    ) {
    }

    #[Route('/haberler', name: 'app_news_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $slug = $request->query->get('kategori');
        $category = null;
        if (\is_string($slug) && '' !== $slug) {
            $slug = mb_strtolower($slug, 'UTF-8');
            if (1 !== preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
                throw $this->createNotFoundException('Haber kategorisi bulunamadı.');
            }
            $category = $this->categories->findOneBySlug($slug);
            if (!$category instanceof NewsCategory) {
                throw $this->createNotFoundException('Haber kategorisi bulunamadı.');
            }
        }
        $pageParam = $request->query->get('sayfa');
        $page = \is_string($pageParam) && 1 === preg_match('/^[1-9]\d{0,4}$/', $pageParam) ? (int) $pageParam : 1;

        return $this->render('news/index.html.twig', [
            'page' => $this->articles->listPublicPage($page, self::PAGE_SIZE, $category),
            'categories' => $this->categories->findWithPublishedArticles(),
            'selected_category' => $category,
            'active_category_slug' => $category?->getSlug() ?? '',
            'canonical_url' => null !== $category
                ? $this->generateUrl('app_news_index', ['kategori' => $category->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL)
                : $this->generateUrl('app_news_index', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    #[Route('/haberler/{slug}', name: 'app_news_show', methods: ['GET'], requirements: ['slug' => '[a-z0-9-]{1,180}'])]
    public function show(string $slug): Response
    {
        $article = $this->articles->findPublishedBySlug($slug);
        if (null === $article) {
            throw $this->createNotFoundException();
        }
        $canonical = $this->generateUrl('app_news_show', ['slug' => $article->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL);
        $resolved = $this->seo->resolve(
            $article->getTitle().' — Testlig',
            $article->getSummary(),
            $article->getTitle().' — Testlig',
            $article->getSummary(),
            $article->getSeoTitle(),
            $article->getSeoDescription(),
            $article->getOgTitle(),
            $article->getOgDescription(),
        );

        return $this->render('news/show.html.twig', [
            'article' => $article,
            'meta_title' => $resolved->title,
            'meta_description' => $resolved->description,
            'og_title' => $resolved->ogTitle,
            'og_description' => $resolved->ogDescription,
            'canonical_url' => $canonical,
            'structured_data' => [
                '@context' => 'https://schema.org',
                '@type' => 'NewsArticle',
                'headline' => mb_substr($article->getTitle(), 0, 110),
                'description' => $article->getSummary(),
                'datePublished' => $article->getPublishedAt()?->format(\DATE_ATOM),
                'mainEntityOfPage' => $canonical,
                'inLanguage' => 'tr',
                'publisher' => ['@type' => 'Organization', 'name' => 'Testlig'],
            ],
        ]);
    }
}
