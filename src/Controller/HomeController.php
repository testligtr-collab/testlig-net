<?php

declare(strict_types=1);

namespace App\Controller;

use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\FeatureFlags;
use App\Homepage\HeroButtonTargetCatalog;
use App\Homepage\HeroSlide;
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
        private readonly FeatureFlags $featureFlags,
    ) {
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function __invoke(): Response
    {
        $resolved = $this->sectionLayoutResolver->resolve();
        $hero = $this->heroSlideLayoutResolver->resolve();

        return $this->render('home/index.html.twig', [
            'view' => HomepageView::demo($this->catalog->gradesWithContent(), $this->featureFlags->isEnabled(FeatureFlag::HighSchool)),
            'news_items' => $this->featureFlags->isEnabled(FeatureFlag::News) ? $this->articles->findPublished(3) : [],
            'homepage_sections' => $resolved->visibleSections,
            'hero_slides' => array_map($this->withoutClosedButton(...), $hero->slides),
            'seo' => $this->seoResolver->resolve(),
        ]);
    }

    /**
     * A slide whose button points at a switched-off module keeps its text and image but loses the button.
     */
    private function withoutClosedButton(HeroSlide $slide): HeroSlide
    {
        if (null === $slide->buttonTargetKey) {
            return $slide;
        }
        $route = HeroButtonTargetCatalog::find($slide->buttonTargetKey)?->route;

        return $this->featureFlags->isRouteEnabled($route) ? $slide : $slide->withoutButton();
    }
}
