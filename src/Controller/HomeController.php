<?php

declare(strict_types=1);

namespace App\Controller;

use App\Homepage\HomepageView;
use App\Repository\NewsArticleRepository;
use App\Service\Homepage\HeroSlideLayoutResolver;
use App\Service\Homepage\HomepageSectionLayoutResolver;
use App\Service\Homepage\HomepageSeoResolver;
use App\Service\PublicCatalogQuery;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController extends AbstractController
{
    public function __construct(
        private readonly NewsArticleRepository $articles,
        private readonly PublicCatalogQuery $catalog,
        private readonly HomepageSectionLayoutResolver $sectionLayoutResolver,
        private readonly HeroSlideLayoutResolver $heroSlideLayoutResolver,
        private readonly HomepageSeoResolver $seoResolver,
    ) {
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function __invoke(): Response
    {
        $resolved = $this->sectionLayoutResolver->resolve();
        $hero = $this->heroSlideLayoutResolver->resolve();

        return $this->render('home/index.html.twig', [
            'view' => HomepageView::demo($this->catalog->gradesWithContent()),
            'news_items' => $this->articles->findPublished(3),
            'homepage_sections' => $resolved->visibleSections,
            'hero_slides' => $hero->slides,
            'seo' => $this->seoResolver->resolve(),
        ]);
    }
}
