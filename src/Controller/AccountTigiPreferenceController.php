<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Tigi\TigiPreferenceManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class AccountTigiPreferenceController extends AbstractController
{
    public function __construct(
        private readonly TigiPreferenceManager $preferences,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route('/hesabim/tercihler', name: 'app_account_preferences', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_USER')]
    public function __invoke(Request $request): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        if ($request->isMethod('POST')) {
            if (!$this->csrf->isTokenValid(new CsrfToken('account_tigi_preferences', $request->request->getString('_token')))) {
                throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
            }
            $this->preferences->save(
                $user->getId(),
                $request->request->getBoolean('tigi'),
                $request->request->getBoolean('whatsapp'),
            );
            $this->addFlash('success', 'Tercihler kaydedildi.');

            return $this->redirectToRoute('app_account_preferences');
        }

        $row = $this->preferences->findFor($user);

        return $this->render('account/preferences.html.twig', [
            'show_tigi' => $row?->showsTigi() ?? true,
            'show_whatsapp' => $row?->showsWhatsapp() ?? true,
        ]);
    }
}
