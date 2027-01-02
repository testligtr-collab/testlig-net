<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\LegalConsent;
use App\Entity\User;
use App\EventSubscriber\LegalConsentGateSubscriber;
use App\Legal\LegalConsentRecorder;
use App\Legal\LegalTextCatalog;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Asks a signed-in user to accept the current terms of use and privacy notice once.
 */
final class LegalConsentController extends AbstractController
{
    private const CSRF = 'legal_consent';

    public function __construct(
        private readonly LegalConsentRecorder $recorder,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/hesabim/onay', name: 'app_account_legal_consent', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_USER')]
    public function __invoke(Request $request): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $session = $request->getSession();
        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
                throw new AccessDeniedHttpException('Geçersiz istek.');
            }
            if ('1' === $request->request->getString('kabul')) {
                $this->recorder->recordCurrent($user, LegalConsent::CHANNEL_RECONSENT);
                $this->entityManager->flush();
                $session->remove(LegalConsentGateSubscriber::SESSION_OK);
                $target = $session->get(LegalConsentGateSubscriber::SESSION_RETURN);
                $session->remove(LegalConsentGateSubscriber::SESSION_RETURN);

                return $this->redirect(\is_string($target) && LegalConsentGateSubscriber::isSafeReturnPath($target) ? $target : $this->generateUrl('app_account'));
            }
            $error = 'Devam etmek için kutuyu işaretlemelisin.';
        } elseif ($this->recorder->hasAcceptedCurrent($user)) {
            return $this->redirectToRoute('app_account');
        }

        $response = $this->render('account/legal_consent.html.twig', [
            'error' => $error,
            'terms' => LegalTextCatalog::find('kullanim-kosullari'),
            'privacy' => LegalTextCatalog::find('gizlilik'),
            'children' => LegalTextCatalog::find('cocuk-ve-veli-bilgilendirmesi'),
        ]);
        if (null !== $error) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
