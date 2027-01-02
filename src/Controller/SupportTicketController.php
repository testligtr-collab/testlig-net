<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Exception\SupportTicketException;
use App\Http\LenientInt;
use App\Repository\SupportTicketRepository;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\FreshUserLoader;
use App\Service\Support\SupportTicketManager;
use App\Service\Support\SupportTicketText;
use Doctrine\DBAL\LockMode;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Signed-in user support tickets: create with subject + body only, list own tickets, read own ticket and reply.
 * Another user's ticket id answers 404 so existence never leaks.
 */
#[Route('/destek')]
#[IsGranted('ROLE_USER')]
final class SupportTicketController extends AbstractController
{
    private const CSRF_CREATE = 'support_ticket_create';
    private const CSRF_THREAD = 'support_ticket_thread';
    private const ID = '[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';
    private const PAGE_SIZE = 20;

    public function __construct(
        private readonly FreshUserLoader $freshUsers,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly SupportTicketRepository $tickets,
        private readonly SupportTicketManager $manager,
    ) {
    }

    #[Route('', name: 'app_support_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $actor = $this->requireActiveUser();
        $page = $this->tickets->ownerPage($actor, max(1, LenientInt::get($request->query, 'page', 1)), self::PAGE_SIZE);

        return $this->noStore($this->render('support/index.html.twig', [
            'page' => $page,
        ]));
    }

    #[Route('/yeni', name: 'app_support_new', methods: ['GET', 'POST'])]
    public function create(Request $request): Response
    {
        $actor = $this->requireActiveUser();

        $subject = '';
        $body = '';
        $requestToken = Uuid::v4()->toRfc4122();
        $errors = [];
        $status = Response::HTTP_OK;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF_CREATE, $request->request->getString('_token'))) {
                throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
            }

            $subject = $request->request->getString('subject');
            $body = $request->request->getString('body');
            $postedToken = strtolower(trim($request->request->getString('request_token')));
            if (SupportTicketText::isRequestToken($postedToken)) {
                $requestToken = $postedToken;
            }

            $errors = $this->fieldErrors($subject, $body);
            if (!SupportTicketText::isRequestToken($postedToken)) {
                $errors['form'] = SupportTicketException::invalidForm()->getMessage();
            }

            if ([] !== $errors) {
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            } else {
                try {
                    $result = $this->manager->create($actor, $requestToken, $subject, $body);
                    $this->addFlash(
                        'success',
                        $result->created
                            ? 'Destek talebin alındı. Yanıt geldiğinde bu sayfada görebilirsin.'
                            : 'Bu destek talebi daha önce gönderildi; ikinci kez oluşturulmadı.',
                    );

                    return $this->noStore($this->redirectToRoute('app_support_show', [
                        'id' => $result->ticketId->toRfc4122(),
                    ], Response::HTTP_SEE_OTHER));
                } catch (SupportTicketException $exception) {
                    [$errors, $status] = $this->mapCreateError($exception);
                }
            }
        }

        return $this->noStore($this->render('support/new.html.twig', [
            'subject' => $subject,
            'body' => $body,
            'request_token' => $requestToken,
            'errors' => $errors,
            'subject_min' => SupportTicketText::SUBJECT_MIN,
            'subject_max' => SupportTicketText::SUBJECT_MAX,
            'body_min' => SupportTicketText::BODY_MIN,
            'body_max' => SupportTicketText::BODY_MAX,
            'csrf_token_id' => self::CSRF_CREATE,
        ], new Response(status: $status)));
    }

    #[Route('/{id}', name: 'app_support_show', methods: ['GET'], requirements: ['id' => self::ID])]
    public function show(string $id): Response
    {
        $actor = $this->requireActiveUser();
        $ticket = $this->tickets->findOwnedById($actor, Uuid::fromString($id));
        if (null === $ticket) {
            throw new NotFoundHttpException('Not Found');
        }

        return $this->noStore($this->render('support/show.html.twig', [
            'ticket' => $ticket,
            'messages' => $this->tickets->messagesFor($ticket),
            'csrf_thread_id' => self::CSRF_THREAD,
            'body_min' => SupportTicketText::BODY_MIN,
            'body_max' => SupportTicketText::BODY_MAX,
        ]));
    }

    #[Route('/{id}/yaz', name: 'app_support_follow_up', methods: ['POST'], requirements: ['id' => self::ID])]
    public function followUp(Request $request, string $id): Response
    {
        $actor = $this->requireActiveUser();
        if (!$this->isCsrfTokenValid(self::CSRF_THREAD, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }
        $version = $request->request->getString('expected_version');
        try {
            $this->manager->followUp($actor, Uuid::fromString($id), ctype_digit($version) ? (int) $version : -1, $request->request->getString('message'));
            $this->addFlash('success', 'Mesajın gönderildi. Destek ekibi yanıtlayınca bildirim alırsın.');
        } catch (SupportTicketException $exception) {
            $this->threadError($exception);
        }

        return $this->noStore($this->redirectToRoute('app_support_show', ['id' => $id], Response::HTTP_SEE_OTHER));
    }

    #[Route('/{id}/kapat', name: 'app_support_close', methods: ['POST'], requirements: ['id' => self::ID])]
    public function close(Request $request, string $id): Response
    {
        $actor = $this->requireActiveUser();
        if (!$this->isCsrfTokenValid(self::CSRF_THREAD, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }
        $version = $request->request->getString('expected_version');
        try {
            $this->manager->close($actor, Uuid::fromString($id), ctype_digit($version) ? (int) $version : -1);
            $this->addFlash('success', 'Talebin kapatıldı.');
        } catch (SupportTicketException $exception) {
            $this->threadError($exception);
        }

        return $this->noStore($this->redirectToRoute('app_support_show', ['id' => $id], Response::HTTP_SEE_OTHER));
    }

    private function threadError(SupportTicketException $exception): void
    {
        if (SupportTicketException::REASON_UNAUTHORIZED === $exception->getReason()) {
            throw new AccessDeniedHttpException('Bu işlem için yetkiniz yok.', $exception);
        }
        if (SupportTicketException::REASON_NOT_FOUND === $exception->getReason()) {
            throw new NotFoundHttpException('Not Found', $exception);
        }
        $this->addFlash('error', $exception->getMessage());
    }

    /**
     * @return array<string, string>
     */
    private function fieldErrors(string $subject, string $body): array
    {
        $errors = [];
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
            SupportTicketException::REASON_UNAUTHORIZED => throw new AccessDeniedHttpException('Bu işlem için yetkiniz yok.', $exception),
            SupportTicketException::REASON_INVALID_SUBJECT => [['subject' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY],
            SupportTicketException::REASON_INVALID_BODY => [['body' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY],
            SupportTicketException::REASON_RATE_LIMITED => [['form' => $exception->getMessage()], Response::HTTP_TOO_MANY_REQUESTS],
            SupportTicketException::REASON_CONFLICT => [['form' => $exception->getMessage()], Response::HTTP_CONFLICT],
            default => [['form' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY],
        };
    }

    private function requireActiveUser(): User
    {
        $sessionUser = $this->getUser();
        if (!$sessionUser instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $fresh = $this->freshUsers->findFreshLockedUser($sessionUser->getId(), LockMode::NONE);
        if (!$fresh instanceof User || !$this->activeUsers->isActiveAndVerified($fresh)) {
            throw new AccessDeniedHttpException('Bu sayfa için yetkiniz yok.');
        }

        return $fresh;
    }

    private function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
