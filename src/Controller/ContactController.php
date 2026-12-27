<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Exception\SupportTicketException;
use App\Service\Contact\ContactSupportResolver;
use App\Service\Support\SupportTicketManager;
use App\Service\Support\SupportTicketText;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Public contact page. Anonymous visitors open a support ticket from this form;
 * the row lands in the same SuperAdmin queue as signed-in /destek tickets.
 */
final class ContactController extends AbstractController
{
    private const CSRF_FORM = 'contact_form';

    public function __construct(
        private readonly ContactSupportResolver $resolver,
        private readonly SupportTicketManager $tickets,
    ) {
    }

    #[Route('/iletisim', name: 'app_contact', methods: ['GET', 'POST'], priority: 10)]
    public function show(Request $request): Response
    {
        $resolved = $this->resolver->resolve();
        $signedIn = $this->getUser() instanceof User;
        $name = '';
        $email = '';
        $subject = '';
        $body = '';
        $requestToken = Uuid::v4()->toRfc4122();
        $errors = [];
        $status = Response::HTTP_OK;

        if ($request->isMethod('POST')) {
            if ($signedIn) {
                return $this->redirectToRoute('app_support_new', [], Response::HTTP_SEE_OTHER);
            }
            if (!$this->isCsrfTokenValid(self::CSRF_FORM, $request->request->getString('_token'))) {
                throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
            }

            $name = $request->request->getString('name');
            $email = $request->request->getString('email');
            $subject = $request->request->getString('subject');
            $body = $request->request->getString('body');
            $postedToken = strtolower(trim($request->request->getString('request_token')));
            if (SupportTicketText::isRequestToken($postedToken)) {
                $requestToken = $postedToken;
            }

            $errors = $this->fieldErrors($name, $email, $subject, $body);
            if (!SupportTicketText::isRequestToken($postedToken)) {
                $errors['form'] = SupportTicketException::invalidForm()->getMessage();
            }

            if ([] !== $errors) {
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            } else {
                try {
                    $result = $this->tickets->createGuest(
                        (string) $request->getClientIp(),
                        $requestToken,
                        $name,
                        $email,
                        $subject,
                        $body,
                    );
                    $this->addFlash(
                        'success',
                        $result->created
                            ? 'Mesajın alındı. Destek ekibi inceleyecek.'
                            : 'Bu mesaj daha önce gönderildi; ikinci kez oluşturulmadı.',
                    );

                    return $this->noStore($this->redirectToRoute('app_contact', [], Response::HTTP_SEE_OTHER));
                } catch (SupportTicketException $exception) {
                    [$errors, $status] = $this->mapCreateError($exception);
                }
            }
        }

        return $this->noStore($this->render('contact/show.html.twig', [
            'resolved' => $resolved,
            'contact_title' => 'İletişim ve Destek',
            'signed_in' => $signedIn,
            'show_form' => !$signedIn,
            'name' => $name,
            'email' => $email,
            'subject' => $subject,
            'body' => $body,
            'request_token' => $requestToken,
            'errors' => $errors,
            'name_min' => SupportTicketText::GUEST_NAME_MIN,
            'name_max' => SupportTicketText::GUEST_NAME_MAX,
            'email_max' => SupportTicketText::GUEST_EMAIL_MAX,
            'subject_min' => SupportTicketText::SUBJECT_MIN,
            'subject_max' => SupportTicketText::SUBJECT_MAX,
            'body_min' => SupportTicketText::BODY_MIN,
            'body_max' => SupportTicketText::BODY_MAX,
            'csrf_token_id' => self::CSRF_FORM,
        ], new Response(status: $status)));
    }

    /**
     * @return array<string, string>
     */
    private function fieldErrors(string $name, string $email, string $subject, string $body): array
    {
        $errors = [];
        try {
            SupportTicketText::guestName($name);
        } catch (\InvalidArgumentException $exception) {
            $errors['name'] = $exception->getMessage();
        }
        try {
            SupportTicketText::guestEmail($email);
        } catch (\InvalidArgumentException $exception) {
            $errors['email'] = $exception->getMessage();
        }
        try {
            SupportTicketText::subject($subject);
        } catch (\InvalidArgumentException $exception) {
            $errors['subject'] = $exception->getMessage();
        }
        try {
            SupportTicketText::body($body);
        } catch (\InvalidArgumentException $exception) {
            $errors['body'] = $exception->getMessage();
        }

        return $errors;
    }

    /**
     * @return array{0: array<string, string>, 1: int}
     */
    private function mapCreateError(SupportTicketException $exception): array
    {
        return match ($exception->getReason()) {
            SupportTicketException::REASON_INVALID_NAME => [['name' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY],
            SupportTicketException::REASON_INVALID_EMAIL => [['email' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY],
            SupportTicketException::REASON_INVALID_SUBJECT => [['subject' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY],
            SupportTicketException::REASON_INVALID_BODY => [['body' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY],
            SupportTicketException::REASON_RATE_LIMITED => [['form' => $exception->getMessage()], Response::HTTP_TOO_MANY_REQUESTS],
            SupportTicketException::REASON_CONFLICT => [['form' => $exception->getMessage()], Response::HTTP_CONFLICT],
            default => [['form' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY],
        };
    }

    private function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
