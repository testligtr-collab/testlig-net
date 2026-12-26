<?php

declare(strict_types=1);

namespace App\Controller;

use App\Enum\SiteCmsKind;
use App\Repository\SiteCmsItemRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public FAQ. Draft rows stay hidden.
 */
final class PublicFaqController extends AbstractController
{
    public function __construct(
        private readonly SiteCmsItemRepository $items,
    ) {
    }

    #[Route('/sss', name: 'app_public_faq', methods: ['GET'], priority: 10)]
    public function show(): Response
    {
        $response = $this->render('faq/show.html.twig', [
            'items' => $this->items->listPublished(SiteCmsKind::Faq),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
