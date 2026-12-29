<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Enum\FeedbackType;
use App\Exception\FeedbackException;
use App\Http\LenientInt;
use App\Repository\FeedbackSubmissionRepository;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\Feedback\FeedbackManager;
use App\Service\Feedback\FeedbackText;
use App\Service\FreshUserLoader;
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
 * Signed-in user feedback: send a suggestion or issue report without expecting a reply, list own entries,
 * read own entry. Another user's id answers 404. Spam is internal; the owner keeps seeing the pre-spam status.
 */
#[Route('/geri-bildirim')]
#[IsGranted('ROLE_USER')]
final class FeedbackController extends AbstractController
{
    private const CSRF_CREATE = 'feedback_create';
    private const ID = '[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';
    private const PAGE_SIZE = 20;

    public function __construct(
        private readonly FreshUserLoader $freshUsers,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly FeedbackSubmissionRepository $feedback,
        private readonly FeedbackManager $manager,
    ) {
    }

    #[Route('', name: 'app_feedback_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $actor = $this->requireActiveUser();
        $page = $this->feedback->ownerPage($actor, max(1, LenientInt::get($request->query, 'page', 1)), self::PAGE_SIZE);

        return $this->noStore($this->render('feedback/index.html.twig', [
            'page' => $page,
        ]));
    }

    #[Route('/yeni', name: 'app_feedback_new', methods: ['GET', 'POST'])]
    public function create(Request $request): Response
    {
        $actor = $this->requireActiveUser();

        $type = '';
        $subject = '';
        $body = '';
        $requestToken = Uuid::v4()->toRfc4122();
        $errors = [];
        $status = Response::HTTP_OK;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF_CREATE, $request->request->getString('_token'))) {
                throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
            }

            $type = $request->request->getString('type');
            $subject = $request->request->getString('subject');
            $body = $request->request->getString('body');
            $postedToken = strtolower(trim($request->request->getString('request_token')));
            if (FeedbackText::isRequestToken($postedToken)) {
                $requestToken = $postedToken;
            }

            $feedbackType = FeedbackType::tryFrom($type);
            $errors = $this->fieldErrors($feedbackType, $subject, $body);
            if (!FeedbackText::isRequestToken($postedToken)) {
                $errors['form'] = FeedbackException::invalidForm()->getMessage();
            }

            if ([] !== $errors || null === $feedbackType) {
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            } else {
                try {
                    $result = $this->manager->create($actor, $requestToken, $feedbackType, $subject, $body);
                    $this->addFlash(
                        'success',
                        $result->created
                            ? 'Geri bildirimin alındı. Teşekkürler; bu kayda yanıt verilmez.'
                            : 'Bu geri bildirim daha önce gönderildi; ikinci kez oluşturulmadı.',
                    );

                    return $this->noStore($this->redirectToRoute('app_feedback_show', [
                        'id' => $result->feedbackId->toRfc4122(),
                    ], Response::HTTP_SEE_OTHER));
                } catch (FeedbackException $exception) {
                    [$errors, $status] = $this->mapCreateError($exception);
                }
            }
        }

        return $this->noStore($this->render('feedback/new.html.twig', [
            'type' => $type,
            'types' => FeedbackType::cases(),
            'subject' => $subject,
            'body' => $body,
            'request_token' => $requestToken,
            'errors' => $errors,
            'subject_min' => FeedbackText::SUBJECT_MIN,
            'subject_max' => FeedbackText::SUBJECT_MAX,
            'body_min' => FeedbackText::BODY_MIN,
            'body_max' => FeedbackText::BODY_MAX,
            'csrf_token_id' => self::CSRF_CREATE,
        ], new Response(status: $status)));
    }

    #[Route('/{id}', name: 'app_feedback_show', methods: ['GET'], requirements: ['id' => self::ID])]
    public function show(string $id): Response
    {
        $actor = $this->requireActiveUser();
        $feedback = $this->feedback->findOwnedById($actor, Uuid::fromString($id));
        if (null === $feedback) {
            throw new NotFoundHttpException('Not Found');
        }

        return $this->noStore($this->render('feedback/show.html.twig', [
            'feedback' => $feedback,
        ]));
    }

    /**
     * @return array<string, string>
     */
    private function fieldErrors(?FeedbackType $type, string $subject, string $body): array
    {
        $errors = [];
        if (null === $type) {
            $errors['type'] = FeedbackException::invalidType()->getMessage();
        }
        try {
            FeedbackText::subject($subject);
        } catch (\InvalidArgumentException $exception) {
            $errors['subject'] = $exception->getMessage();
        }
        try {
            FeedbackText::body($body);
        } catch (\InvalidArgumentException $exception) {
            $errors['body'] = $exception->getMessage();
        }

        return $errors;
    }

    /**
     * @return array{0: array<string, string>, 1: int}
     */
    private function mapCreateError(FeedbackException $exception): array
    {
        return match ($exception->getReason()) {
            FeedbackException::REASON_UNAUTHORIZED => throw new AccessDeniedHttpException('Bu işlem için yetkiniz yok.', $exception),
            FeedbackException::REASON_INVALID_TYPE => [['type' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY],
            FeedbackException::REASON_INVALID_SUBJECT => [['subject' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY],
            FeedbackException::REASON_INVALID_BODY => [['body' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY],
            FeedbackException::REASON_RATE_LIMITED => [['form' => $exception->getMessage()], Response::HTTP_TOO_MANY_REQUESTS],
            FeedbackException::REASON_CONFLICT => [['form' => $exception->getMessage()], Response::HTTP_CONFLICT],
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
