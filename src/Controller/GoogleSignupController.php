<?php

declare(strict_types=1);

namespace App\Controller;

use App\Enum\RegistrationFlow;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\RequiresFeature;
use App\GoogleLogin\GoogleLoginException;
use App\GoogleLogin\GoogleSignup;
use App\Security\LoginFormAuthenticator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Google ile kayıt: Google identity first (via app_login_google), then this page to choose the
 * account type and accept the terms. Closed unless the google_signup flag and Google login are on.
 */
final class GoogleSignupController extends AbstractController
{
    private const CSRF_ID = 'register_google';

    public function __construct(private readonly GoogleSignup $signup)
    {
    }

    #[Route('/kayit/google', name: 'app_register_google', methods: ['GET'])]
    #[RequiresFeature(FeatureFlag::GoogleSignup)]
    public function start(): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_account');
        }
        if (!$this->signup->isOpen()) {
            $this->addFlash('error', 'Google ile kayıt şu an kapalı. E-postayla kaydolabilirsin.');

            return $this->redirectToRoute('app_register');
        }

        return $this->redirectToRoute('app_login_google');
    }

    #[Route('/kayit/microsoft', name: 'app_register_microsoft', methods: ['GET'])]
    #[RequiresFeature(FeatureFlag::MicrosoftSignup)]
    public function startMicrosoft(): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_account');
        }
        if (!$this->signup->isOpen(GoogleSignup::MICROSOFT)) {
            $this->addFlash('error', 'Hotmail/Outlook ile kayıt şu an kapalı. E-postayla kaydolabilirsin.');

            return $this->redirectToRoute('app_register');
        }

        return $this->redirectToRoute('app_login_microsoft');
    }

    /** Shared completion step; the pending identity records which provider verified it. */
    #[Route('/kayit/google/tamamla', name: 'app_register_google_complete', methods: ['GET', 'POST'])]
    public function complete(
        Request $request,
        Security $security,
        #[Autowire(service: 'limiter.registration_ip')]
        RateLimiterFactory $registrationIpLimiter,
    ): Response {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_account');
        }
        $session = $request->getSession();
        $pending = $this->signup->pending($session);
        if (null === $pending || !$this->signup->isOpen($pending['provider'])) {
            $this->addFlash('error', 'Kayıt süresi doldu ya da bu yöntem kapalı. Lütfen yeniden dene.');

            return $this->redirectToRoute('app_register');
        }

        $values = ['first_name' => $pending['given'], 'last_name' => $pending['family'], 'flow' => RegistrationFlow::Student->value, 'agree' => false];
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF_ID, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
            }
            $values = [
                'first_name' => $request->request->getString('first_name'),
                'last_name' => $request->request->getString('last_name'),
                'flow' => $request->request->getString('flow'),
                'agree' => '1' === $request->request->getString('agree_terms'),
            ];
            $flow = RegistrationFlow::tryFrom($values['flow']);
            if (!$values['agree']) {
                $error = 'Devam etmek için kullanım koşullarını ve gizlilik metnini kabul etmelisin.';
            } elseif (null === $flow) {
                $error = 'Hesap türünü seç.';
            } elseif (!$registrationIpLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
                $error = 'Çok fazla istek. Lütfen daha sonra tekrar deneyin.';
            } else {
                try {
                    $user = $this->signup->complete($session, $flow, $values['first_name'], $values['last_name']);
                    $response = $security->login($user, LoginFormAuthenticator::class, 'main');
                    if (RegistrationFlow::TeacherApplication === $flow) {
                        return $this->redirectToRoute('app_teacher_application');
                    }
                    if (RegistrationFlow::InstitutionApplication === $flow) {
                        return $this->redirectToRoute('app_institution_application');
                    }

                    return $response ?? $this->redirectToRoute('app_home');
                } catch (GoogleLoginException $exception) {
                    $error = $exception->getMessage();
                } catch (AuthenticationException) {
                    $error = 'Hesabın oluşturuldu ama giriş yapılamadı. Giriş sayfasından yeniden dene.';
                }
            }
        }

        $response = $this->render('security/register_google_complete.html.twig', [
            'email' => $pending['email'],
            'provider' => $pending['provider'],
            'values' => $values,
            'flows' => RegistrationFlow::publicChoices(),
            'error' => $error,
            'csrf_id' => self::CSRF_ID,
        ], new Response(status: null === $error ? 200 : 422));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
