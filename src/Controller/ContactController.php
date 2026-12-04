<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Contact\ContactSupportResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Anonymous visitor contact page showing only the published public support channels.
 */
final class ContactController extends AbstractController
{
    public function __construct(
        private readonly ContactSupportResolver $resolver,
    ) {
    }

    #[Route('/iletisim', name: 'app_contact', methods: ['GET'], priority: 10)]
    public function show(): Response
    {
        $resolved = $this->resolver->resolve();

        $response = $this->render('contact/show.html.twig', [
            'resolved' => $resolved,
            'contact_title' => 'İletişim ve Destek',
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
