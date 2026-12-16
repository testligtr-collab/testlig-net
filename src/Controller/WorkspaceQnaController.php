<?php

declare(strict_types=1);

namespace App\Controller;

use App\Controller\Admin\AdminBaseController;
use App\Entity\User;
use App\Exception\QnaException;
use App\Repository\QnaQuestionRepository;
use App\Security\AdminAuthorization;
use App\Service\Admin\AdminNavBuilder;
use App\Service\FreshUserLoader;
use App\Service\Qna\QnaAnswerManager;
use App\Service\Qna\QnaExpertQuery;
use App\Service\Qna\QnaExpertScopeResolverInterface;
use App\Service\Qna\QnaText;
use Doctrine\DBAL\LockMode;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Expert teacher Q&A queue, detail, and atomic single-answer POST inside the workspace shell.
 * Enforces active+verified ROLE_EXPERT_TEACHER plus server-side subject scope (fail-closed).
 */
#[Route('/calisma-alani/soru-cevap')]
#[IsGranted('ROLE_USER')]
final class WorkspaceQnaController extends AdminBaseController
{
    private const CSRF_ANSWER = 'workspace_qna_answer';
    private const ID = '[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly FreshUserLoader $freshUsers,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly QnaExpertScopeResolverInterface $scopeResolver,
        private readonly QnaExpertQuery $expertQuery,
        private readonly QnaQuestionRepository $questions,
        private readonly QnaAnswerManager $answerManager,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('', name: 'app_workspace_qna_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $actor = $this->requireExpertActor();
        $filter = 'yanitlanan' === $request->query->getString('durum') ? 'answered' : 'pending';
        $result = $this->expertQuery->listForExpert($actor, $filter);

        return $this->renderAdmin('workspace/qna/index.html.twig', [
            'scope' => $result['scope'],
            'assigned_subjects' => $result['assigned_subjects'],
            'rows' => $result['rows'],
            'pending_count' => $result['pending_count'],
            'answered_count' => $result['answered_count'],
            'active_filter' => $filter,
        ]);
    }

    #[Route('/{id}', name: 'app_workspace_qna_show', methods: ['GET'], requirements: ['id' => self::ID])]
    public function show(string $id): Response
    {
        $actor = $this->requireExpertActor();
        $questionId = Uuid::fromString($id);
        $this->assertScopeAllowsQuestion($actor, $questionId);

        $detail = $this->expertQuery->detailForExpert($actor, $questionId);
        if (null === $detail) {
            throw new NotFoundHttpException('Soru kaydı bulunamadı.');
        }

        return $this->renderAdmin('workspace/qna/show.html.twig', [
            'detail' => $detail,
            'answer_text' => '',
            'errors' => [],
            'answer_min' => QnaText::ANSWER_MIN,
            'answer_max' => QnaText::ANSWER_MAX,
            'csrf_token_id' => self::CSRF_ANSWER,
        ]);
    }

    #[Route('/{id}/yanitla', name: 'app_workspace_qna_answer', methods: ['POST'], requirements: ['id' => self::ID])]
    public function answer(Request $request, string $id): Response
    {
        $actor = $this->requireExpertActor();
        $questionId = Uuid::fromString($id);
        $this->assertScopeAllowsQuestion($actor, $questionId);

        if (!$this->isCsrfTokenValid(self::CSRF_ANSWER, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }

        $answerText = $request->request->getString('answer_text');
        $errors = [];
        $status = Response::HTTP_OK;

        try {
            $this->answerManager->recordAnswer($actor, $questionId, $answerText);
            $this->addFlash('success', 'Yanıt kaydedildi.');

            return $this->redirectToRoute('app_workspace_qna_show', ['id' => $id], Response::HTTP_SEE_OTHER);
        } catch (QnaException $exception) {
            $reason = $exception->getReason();
            if (QnaException::REASON_UNAUTHORIZED === $reason) {
                throw new AccessDeniedHttpException('Bu işlem için yetkiniz yok.');
            }
            if (QnaException::REASON_QUESTION_HIDDEN === $reason) {
                throw new AccessDeniedHttpException('Bu soru kaydına şu anda erişilemiyor.');
            }
            if (QnaException::REASON_NOT_FOUND === $reason) {
                throw new NotFoundHttpException('Soru kaydı bulunamadı.');
            }
            if (QnaException::REASON_ALREADY_ANSWERED === $reason || QnaException::REASON_CONFLICT === $reason) {
                $errors['form'] = $exception->getMessage();
                $status = Response::HTTP_CONFLICT;
            } elseif (QnaException::REASON_RATE_LIMITED === $reason) {
                $errors['form'] = $exception->getMessage();
                $status = Response::HTTP_TOO_MANY_REQUESTS;
            } else {
                $errors['answer_text'] = $exception->getMessage();
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            }
        }

        $detail = $this->expertQuery->detailForExpert($actor, $questionId);
        if (null === $detail) {
            throw new NotFoundHttpException('Soru kaydı bulunamadı.');
        }

        return $this->renderAdmin('workspace/qna/show.html.twig', [
            'detail' => $detail,
            'answer_text' => $answerText,
            'errors' => $errors,
            'answer_min' => QnaText::ANSWER_MIN,
            'answer_max' => QnaText::ANSWER_MAX,
            'csrf_token_id' => self::CSRF_ANSWER,
        ], new Response(status: $status));
    }

    private function requireExpertActor(): User
    {
        $sessionUser = $this->requireActorUser();
        $fresh = $this->freshUsers->findFreshLockedUser($sessionUser->getId(), LockMode::NONE);
        if (!$fresh instanceof User || !$this->adminAuthorization->canAccessExpertQnaQueue($fresh)) {
            throw new AccessDeniedHttpException('Bu sayfa için yetkiniz yok.');
        }

        return $fresh;
    }

    private function assertScopeAllowsQuestion(User $actor, Uuid $questionId): void
    {
        $scope = $this->scopeResolver->resolve($actor);
        if (!$scope->hasAuthorizedSubjects()) {
            // Opaque 404: same response as a missing id (no existence oracle).
            throw new NotFoundHttpException('Soru kaydı bulunamadı.');
        }

        $question = $this->questions->findFreshById($questionId);
        if (null === $question) {
            throw new NotFoundHttpException('Soru kaydı bulunamadı.');
        }
        if (!$this->scopeResolver->canAccessQuestion($actor, $question)) {
            throw new NotFoundHttpException('Soru kaydı bulunamadı.');
        }
    }
}
