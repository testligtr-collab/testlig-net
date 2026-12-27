<?php

declare(strict_types=1);

namespace App\Controller;

use App\Legal\LegalTextCatalog;
use App\Repository\SitePageRepository;
use App\Seo\ContentSeoResolver;
use App\Service\SitePage\SitePageText;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Visitor-facing managed site pages (/sayfalar/{slug}).
 *
 * Only published pages are served; drafts, unpublished and unknown slugs return
 * a controlled 404. Responses are strictly no-store so an unpublished page is
 * never served stale from a shared/browser cache. There is no public index in V1.
 */
final class SitePageController extends AbstractController
{
    public function __construct(
        private readonly SitePageRepository $pages,
        private readonly ContentSeoResolver $seo,
    ) {
    }

    #[Route(
        '/sayfalar/{slug}',
        name: 'app_public_page_show',
        methods: ['GET'],
        requirements: ['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*'],
        priority: 10,
    )]
    public function show(string $slug): Response
    {
        $legalKey = LegalTextCatalog::keyForSlug($slug);
        if (null !== $legalKey) {
            $legal = LegalTextCatalog::find($legalKey);
            \assert(null !== $legal);

            return $this->redirectToRoute($legal['route'], [], Response::HTTP_MOVED_PERMANENTLY);
        }

        $page = $this->pages->findPublishedBySlug($slug);
        if (null === $page) {
            throw $this->createNotFoundException('Sayfa bulunamadı.');
        }

        $canonical = $this->generateUrl('app_public_page_show', ['slug' => $page->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL);

        // Per-field resolution: a valid stored override wins, an empty one falls
        // back to the page title/summary and existing Open Graph defaults.
        $resolved = $this->seo->resolve(
            $page->getTitle().' — Testlig',
            $page->getSummary(),
            $page->getTitle().' — Testlig',
            $page->getSummary(),
            $page->getSeoTitle(),
            $page->getSeoDescription(),
            $page->getOgTitle(),
            $page->getOgDescription(),
        );

        $response = $this->render('pages/show.html.twig', [
            'page' => $page,
            'meta_title' => $resolved->title,
            'meta_description' => $resolved->description,
            'og_title' => $resolved->ogTitle,
            'og_description' => $resolved->ogDescription,
            'published_at_label' => null !== $page->getPublishedAt()
                ? SitePageText::formatIstanbul($page->getPublishedAt())
                : '',
            'canonical_url' => $canonical,
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
