<?php

declare(strict_types=1);

namespace App\Controller;

use App\MicrosoftLogin\MicrosoftLogin;
use App\MicrosoftLogin\MicrosoftLoginException;
use App\Security\LoginFormAuthenticator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * M02 Hotmail/Outlook ile giriş: /giris/microsoft starts, /giris/microsoft/donus finishes (both under the public /giris path).
 */
final class MicrosoftLoginController extends AbstractController
{
    public function __construct(
        private readonly MicrosoftLogin $microsoft,
        private readonly \App\GoogleLogin\GoogleSignup $signup,
    ) {
    }

    #[Route('/giris/microsoft', name: 'app_login_microsoft', methods: ['GET'])]
    public function start(Request $request): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_home');
        }
        try {
            return $this->redirect($this->microsoft->authorizationUrl($request->getSession(), $this->redirectUri()));
        } catch (MicrosoftLoginException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_login');
        }
    }

    #[Route('/giris/microsoft/donus', name: 'app_login_microsoft_callback', methods: ['GET'])]
    public function callback(Request $request, Security $security): Response
    {
        if ('' !== $request->query->getString('error')) {
            $this->addFlash('error', 'Hotmail/Outlook ile giriş iptal edildi.');

            return $this->redirectToRoute('app_login');
        }
        try {
            $user = $this->microsoft->accountFor($request->getSession(), $request->query->getString('state'), $request->query->getString('code'), $this->redirectUri());
            $response = $security->login($user, LoginFormAuthenticator::class, 'main');
        } catch (\App\MicrosoftLogin\MicrosoftSignupRequiredException $claims) {
            if (!$this->signup->isOpen(\App\GoogleLogin\GoogleSignup::MICROSOFT)) {
                $this->addFlash('error', 'Bu Microsoft hesabının e-postasıyla kayıtlı bir Testlig hesabı yok. Önce kaydol; sonra Hotmail/Outlook ile girebilirsin.');

                return $this->redirectToRoute('app_login');
            }
            $this->signup->remember($request->getSession(), $claims);

            return $this->redirectToRoute('app_register_google_complete');
        } catch (MicrosoftLoginException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_login');
        } catch (AuthenticationException) {
            $this->addFlash('error', 'Bu hesap şu an giriş yapamıyor.');

            return $this->redirectToRoute('app_login');
        }

        return $response ?? $this->redirectToRoute('app_home');
    }

    private function redirectUri(): string
    {
        return $this->generateUrl('app_login_microsoft_callback', [], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
