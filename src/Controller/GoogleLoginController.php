<?php

declare(strict_types=1);

namespace App\Controller;

use App\GoogleLogin\GoogleLogin;
use App\GoogleLogin\GoogleLoginException;
use App\Security\LoginFormAuthenticator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * M02 Google ile giriş: /giris/google starts, /giris/google/donus finishes (both under the public /giris path).
 */
final class GoogleLoginController extends AbstractController
{
    public function __construct(
        private readonly GoogleLogin $google,
        private readonly \App\GoogleLogin\GoogleSignup $signup,
    ) {
    }

    #[Route('/giris/google', name: 'app_login_google', methods: ['GET'])]
    public function start(Request $request): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_home');
        }
        try {
            return $this->redirect($this->google->authorizationUrl($request->getSession(), $this->redirectUri()));
        } catch (GoogleLoginException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_login');
        }
    }

    #[Route('/giris/google/donus', name: 'app_login_google_callback', methods: ['GET'])]
    public function callback(Request $request, Security $security): Response
    {
        if ('' !== $request->query->getString('error')) {
            $this->addFlash('error', 'Google ile giriş iptal edildi.');

            return $this->redirectToRoute('app_login');
        }
        try {
            $user = $this->google->accountFor($request->getSession(), $request->query->getString('state'), $request->query->getString('code'), $this->redirectUri());
            $response = $security->login($user, LoginFormAuthenticator::class, 'main');
        } catch (\App\GoogleLogin\GoogleSignupRequiredException $claims) {
            if (!$this->signup->isOpen()) {
                $this->addFlash('error', 'Bu Google hesabının e-postasıyla kayıtlı bir Testlig hesabı yok. Önce kaydol; sonra Google ile girebilirsin.');

                return $this->redirectToRoute('app_login');
            }
            $this->signup->remember($request->getSession(), $claims);

            return $this->redirectToRoute('app_register_google_complete');
        } catch (GoogleLoginException $exception) {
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
        return $this->generateUrl('app_login_google_callback', [], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
