<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\LenientInt;
use App\School\SchoolSearch;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Province, district and school lookup for signed-in users on the first-login screens.
 */
#[IsGranted('ROLE_USER')]
final class SchoolSearchController extends AbstractController
{
    public function __construct(
        private readonly SchoolSearch $search,
    ) {
    }

    #[Route('/okullar/konumlar', name: 'app_school_places', methods: ['GET'])]
    public function places(Request $request): JsonResponse
    {
        $parent = $request->query->getString('parent');
        $response = $this->json(['locations' => $this->search->places('' === $parent ? null : $parent)]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    #[Route('/okullar/ara', name: 'app_school_search', methods: ['GET'])]
    public function search(Request $request): JsonResponse
    {
        $result = $this->search->search(
            $request->query->getString('district') ?: null,
            $request->query->getString('province') ?: null,
            $request->query->getString('type') ?: null,
            $request->query->getString('q'),
            LenientInt::get($request->query, 'page', 1),
        );
        $response = $this->json($result + ['limit' => SchoolSearch::LIMIT]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
