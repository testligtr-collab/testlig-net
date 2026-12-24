<?php

declare(strict_types=1);

namespace App\Controller;

use App\Legal\LegalTextCatalog;
use App\Repository\SitePageRepository;
use App\Service\SitePage\SitePageText;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class LegalPageController extends AbstractController
{
    public const UPDATED_ON = '28 Eylül 2026';

    public function __construct(
        private readonly SitePageRepository $pages,
    ) {
    }

    #[Route('/gizlilik', name: 'app_legal_privacy', methods: ['GET'])]
    public function privacy(): Response
    {
        return $this->page('gizlilik');
    }

    #[Route('/kullanim-kosullari', name: 'app_legal_terms', methods: ['GET'])]
    public function terms(): Response
    {
        return $this->page('kullanim-kosullari');
    }

    #[Route('/cerez-politikasi', name: 'app_legal_cookies', methods: ['GET'])]
    public function cookies(): Response
    {
        return $this->page('cerez-politikasi');
    }

    #[Route('/cocuk-ve-veli-bilgilendirmesi', name: 'app_legal_children', methods: ['GET'])]
    public function children(): Response
    {
        return $this->page('cocuk-ve-veli-bilgilendirmesi');
    }

    #[Route('/icerik-lisans-kosullari', name: 'app_legal_content_license', methods: ['GET'])]
    public function contentLicense(): Response
    {
        return $this->page('icerik-lisans-kosullari');
    }

    private function page(string $key): Response
    {
        $item = LegalTextCatalog::find($key);
        if (null === $item) {
            throw $this->createNotFoundException();
        }
        $managed = $this->pages->findPublishedBySlug(LegalTextCatalog::slugFor($key));
        if (null !== $managed) {
            $updated = $managed->getPublishedAt() ?? $managed->getUpdatedAt();

            return $this->render('legal/managed.html.twig', [
                'legal_title' => $managed->getTitle(),
                'legal_updated_on' => SitePageText::formatIstanbul($updated),
                'legal_body_text' => $managed->getBody(),
            ]);
        }

        return $this->render($item['template'], [
            'legal_title' => $item['title'],
            'legal_updated_on' => self::UPDATED_ON,
        ]);
    }
}
