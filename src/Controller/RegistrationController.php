<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\RegistrationRequest;
use App\Enum\RegistrationFlow;
use App\Exception\RegistrationFailedException;
use App\Form\RegistrationFormType;
use App\Form\ResendVerificationFormType;
use App\Presentation\RegisterRoleImageResolver;
use App\Service\EmailVerificationSenderInterface;
use App\Service\OutboundMailCapability;
use App\Service\RegistrationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

final class RegistrationController extends AbstractController
{
    private const SESSION_FLOW_KEY = 'registration_flow';
    private const SESSION_EMAIL_DISPATCHED_KEY = 'registration_email_dispatched';

    #[Route('/kayit', name: 'app_register', methods: ['GET'])]
    public function choose(RegisterRoleImageResolver $roleImages): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_account');
        }

        return $this->render('security/register_choose.html.twig', [
            'flows' => RegistrationFlow::publicChoices(),
            'role_images' => $roleImages->availabilityMap(),
        ]);
    }

    #[Route(
        '/kayit/{flow}',
        name: 'app_register_flow',
        requirements: ['flow' => 'ogrenci|veli|ogretmen|kurum'],
        methods: ['GET', 'POST'],
    )]
    public function register(
        Request $request,
        string $flow,
        RegistrationService $registrationService,
        #[Autowire(service: 'limiter.registration_ip')]
        RateLimiterFactory $registrationIpLimiter,
        RegisterRoleImageResolver $roleImages,
    ): Response {
        $registrationFlow = RegistrationFlow::from($flow);
        $roleImageMap = $roleImages->availabilityMap();

        if ($this->getUser()) {
            if (RegistrationFlow::TeacherApplication === $registrationFlow) {
                return $this->redirectToRoute('app_teacher_application');
            }
            if (RegistrationFlow::InstitutionApplication === $registrationFlow) {
                return $this->redirectToRoute('app_institution_application');
            }

            return $this->redirectToRoute('app_account');
        }

        $dto = new RegistrationRequest();
        $dto->flow = $registrationFlow;
        $accountType = $registrationFlow->accountType();
        if (null !== $accountType) {
            $dto->accountType = $accountType;
        }

        $form = $this->createForm(RegistrationFormType::class, $dto);
        $form->handleRequest($request);

        // Path is authoritative; never trust client-supplied flow/accountType.
        $dto->flow = $registrationFlow;
        if (null !== $accountType) {
            $dto->accountType = $accountType;
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $limiter = $registrationIpLimiter->create($request->getClientIp() ?? 'unknown');
            $limit = $limiter->consume(1);
            if (!$limit->isAccepted()) {
                $seconds = max(0, $limit->getRetryAfter()->getTimestamp() - time());

                return $this->render('security/register.html.twig', [
                    'registrationForm' => $form,
                    'flow' => $registrationFlow,
                    'role_images' => $roleImageMap,
                    'rateLimitMessage' => 'Çok fazla istek. Lütfen daha sonra tekrar deneyin.',
                ], new Response(status: 429, headers: ['Retry-After' => (string) $seconds]));
            }

            try {
                $result = $registrationService->register($dto);
                $request->getSession()->set('registration_email_hint', $dto->email);
                $request->getSession()->set(self::SESSION_FLOW_KEY, $registrationFlow->value);
                $request->getSession()->set(self::SESSION_EMAIL_DISPATCHED_KEY, $result->verificationEmailDispatched);

                return $this->redirectToRoute('app_register_check_email');
            } catch (RegistrationFailedException) {
                $this->addFlash(
                    'error',
                    'Kayıt tamamlanamadı. Bilgilerinizi kontrol edin veya farklı bir e-posta deneyin.'
                );
            }
        }

        return $this->render('security/register.html.twig', [
            'registrationForm' => $form,
            'flow' => $registrationFlow,
            'role_images' => $roleImageMap,
        ]);
    }

    #[Route('/kayit/eposta-kontrol', name: 'app_register_check_email', methods: ['GET'])]
    public function checkEmail(Request $request): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_account');
        }

        $flowValue = $request->getSession()->get(self::SESSION_FLOW_KEY);
        $flow = \is_string($flowValue) ? RegistrationFlow::tryFrom($flowValue) : null;
        $emailDispatched = true === $request->getSession()->get(self::SESSION_EMAIL_DISPATCHED_KEY);

        return $this->render('security/check_email.html.twig', [
            'flow' => $flow,
            'emailDispatched' => $emailDispatched,
        ]);
    }

    #[Route('/kayit/dogrulama-yeniden', name: 'app_resend_verification', methods: ['GET', 'POST'])]
    public function resendVerification(
        Request $request,
        EmailVerificationSenderInterface $mailer,
        OutboundMailCapability $outboundMail,
        #[Autowire(service: 'limiter.email_verification_resend')]
        RateLimiterFactory $emailVerificationResendLimiter,
    ): Response {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_account');
        }

        $form = $this->createForm(ResendVerificationFormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $limiter = $emailVerificationResendLimiter->create($request->getClientIp() ?? 'unknown');
            if (!$limiter->consume(1)->isAccepted()) {
                throw new TooManyRequestsHttpException(null, 'Çok fazla istek. Lütfen daha sonra tekrar deneyin.');
            }

            if (!$outboundMail->canDeliver()) {
                $this->addFlash(
                    'error',
                    'E-posta gönderimi şu an yapılandırılmamış. Lütfen daha sonra tekrar deneyin.'
                );

                return $this->redirectToRoute('app_resend_verification');
            }

            /** @var array{email?: string} $data */
            $data = $form->getData() ?? [];
            $mailer->requestResend((string) ($data['email'] ?? ''));

            $this->addFlash(
                'success',
                'Eğer bu e-posta ile doğrulanmayı bekleyen bir hesap varsa, doğrulama bağlantısı gönderildi.'
            );

            return $this->redirectToRoute('app_resend_verification');
        }

        return $this->render('security/resend_verification.html.twig', [
            'resendForm' => $form,
            'mailAvailable' => $outboundMail->canDeliver(),
        ]);
    }
}
