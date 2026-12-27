<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\QnaStudentQuestionDetail;
use App\Entity\User;
use App\Enum\QnaContentReportReason;
use App\Enum\QnaContentReportTarget;
use App\Enum\UserRole;
use App\Exception\QnaException;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\FreshUserLoader;
use App\Service\Qna\QnaContentReportManager;
use App\Service\Qna\QnaQuestionManager;
use App\Service\Qna\QnaStudentQuery;
use App\Service\Qna\QnaStudentTopicResolver;
use App\Service\Qna\QnaText;
use App\Service\StudentProfileManager;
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
 * Student platform Q&A: create question on server-verified topic, list own questions,
 * and view own question detail + expert answer.
 */
#[Route('/ogrenci/soru-cevap')]
#[IsGranted('ROLE_STUDENT')]
final class StudentQnaController extends AbstractController
{
    private const CSRF_CREATE = 'student_qna_create';
    private const CSRF_REPORT_PREFIX = 'student_qna_report_';
    private const ID = '[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';

    public function __construct(
        private readonly FreshUserLoader $freshUsers,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly StudentProfileManager $profiles,
        private readonly QnaStudentTopicResolver $topicResolver,
        private readonly QnaStudentQuery $studentQuery,
        private readonly QnaQuestionManager $questionManager,
        private readonly QnaContentReportManager $reportManager,
    ) {
    }

    #[Route('', name: 'app_student_qna_index', methods: ['GET'])]
    public function index(): Response
    {
        $actor = $this->requireActiveStudent();
        if ($actor instanceof Response) {
            return $actor;
        }

        return $this->render('student/qna/index.html.twig', [
            'rows' => $this->studentQuery->listForStudent($actor),
            'has_eligible_topics' => [] !== $this->topicResolver->listEligibleTopicsForStudent($actor),
        ]);
    }

    #[Route('/yeni', name: 'app_student_qna_new', methods: ['GET', 'POST'])]
    public function create(Request $request): Response
    {
        $actor = $this->requireActiveStudent();
        if ($actor instanceof Response) {
            return $actor;
        }

        $eligibleTopics = $this->topicResolver->listEligibleTopicsForStudent($actor);
        $selectedKey = '';
        $questionText = '';
        $errors = [];
        $status = Response::HTTP_OK;

        if ($request->isMethod('GET')) {
            $subjectSlug = $request->query->getString('ders');
            $unitSlug = $request->query->getString('unite');
            $topicSlug = $request->query->getString('konu');
            if ('' !== $subjectSlug && '' !== $unitSlug && '' !== $topicSlug) {
                $preselected = $this->topicResolver->resolveEligibleTopicForStudent($actor, $subjectSlug, $unitSlug, $topicSlug);
                if (null !== $preselected) {
                    $selectedKey = \sprintf(
                        '%s/%s/%s',
                        $preselected->catalogSubject->getSlug(),
                        $preselected->catalogUnit->getSlug(),
                        $preselected->catalogTopic->getSlug(),
                    );
                } else {
                    $errors['topic'] = 'Seçilen konu bu hesap için soru sormaya açık değil.';
                }
            } elseif (1 === \count($eligibleTopics)) {
                $selectedKey = $eligibleTopics[0]->topicKey;
            }
        }

        if ($request->isMethod('POST')) {
            $token = $request->request->getString('_token');
            if (!$this->isCsrfTokenValid(self::CSRF_CREATE, $token)) {
                throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
            }

            $selectedKey = trim($request->request->getString('topic_key'));
            $questionText = $request->request->getString('question_text');
            $resolved = '' !== $selectedKey ? $this->topicResolver->resolveByTopicKey($actor, $selectedKey) : null;

            if (null === $resolved) {
                $errors['topic'] = 'Lütfen erişiminizin açık olduğu geçerli bir konu seçin.';
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            } else {
                try {
                    $created = $this->questionManager->create(
                        $actor,
                        $resolved->catalogSubject->getSlug(),
                        $resolved->catalogUnit->getSlug(),
                        $resolved->catalogTopic->getSlug(),
                        $questionText,
                    );
                    $this->addFlash('success', 'Sorun gönderildi. Uzman yanıtı geldiğinde burada görebilirsin.');

                    return $this->redirectToRoute('app_student_qna_show', [
                        'id' => $created->getId()->toRfc4122(),
                    ], Response::HTTP_SEE_OTHER);
                } catch (QnaException $exception) {
                    if (QnaException::REASON_UNAUTHORIZED === $exception->getReason()) {
                        throw new AccessDeniedHttpException('Bu işlem için yetkiniz yok.');
                    }
                    if (QnaException::REASON_TOPIC_NOT_ACCESSIBLE === $exception->getReason()) {
                        $errors['topic'] = $exception->getMessage();
                        $status = Response::HTTP_UNPROCESSABLE_ENTITY;
                    } elseif (QnaException::REASON_RATE_LIMITED === $exception->getReason()) {
                        $errors['form'] = $exception->getMessage();
                        $status = Response::HTTP_TOO_MANY_REQUESTS;
                    } else {
                        $errors['question_text'] = $exception->getMessage();
                        $status = Response::HTTP_UNPROCESSABLE_ENTITY;
                    }
                }
            }
        }

        return $this->render('student/qna/new.html.twig', [
            'topics' => $eligibleTopics,
            'selected_key' => $selectedKey,
            'question_text' => $questionText,
            'errors' => $errors,
            'question_min' => QnaText::QUESTION_MIN,
            'question_max' => QnaText::QUESTION_MAX,
            'csrf_token_id' => self::CSRF_CREATE,
        ], new Response(status: $status));
    }

    #[Route('/{id}', name: 'app_student_qna_show', methods: ['GET'], requirements: ['id' => self::ID])]
    public function show(string $id): Response
    {
        $actor = $this->requireActiveStudent();
        if ($actor instanceof Response) {
            return $actor;
        }

        $detail = $this->studentQuery->detailForStudent($actor, Uuid::fromString($id));
        if (null === $detail) {
            throw new NotFoundHttpException('Not Found');
        }

        return $this->renderStudentShow($actor, $detail);
    }

    #[Route('/{id}/bildir', name: 'app_student_qna_report', methods: ['POST'], requirements: ['id' => self::ID])]
    public function report(Request $request, string $id): Response
    {
        $actor = $this->requireActiveStudent();
        if ($actor instanceof Response) {
            return $actor;
        }

        $questionId = Uuid::fromString($id);
        $detail = $this->studentQuery->detailForStudent($actor, $questionId);
        if (null === $detail) {
            throw new NotFoundHttpException('Not Found');
        }

        if (!$this->isCsrfTokenValid(self::CSRF_REPORT_PREFIX.$id, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }

        try {
            $this->reportManager->reportStudentAnswer(
                $actor,
                $questionId,
                $request->request->getString('reason'),
                $request->request->getString('note'),
            );
            $this->addFlash('success', 'Bildirimin alındı. İnceleme kuyruğuna eklendi.');

            return $this->redirectToRoute('app_student_qna_show', ['id' => $id], Response::HTTP_SEE_OTHER);
        } catch (QnaException $exception) {
            if (QnaException::REASON_UNAUTHORIZED === $exception->getReason()) {
                throw new AccessDeniedHttpException('Bu işlem için yetkiniz yok.');
            }
            if (QnaException::REASON_NOT_FOUND === $exception->getReason()) {
                throw new NotFoundHttpException('Not Found');
            }

            $status = QnaException::REASON_RATE_LIMITED === $exception->getReason()
                ? Response::HTTP_TOO_MANY_REQUESTS
                : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->renderStudentShow($actor, $detail, $exception->getMessage(), $status);
        }
    }

    private function renderStudentShow(
        User $actor,
        QnaStudentQuestionDetail $detail,
        ?string $reportError = null,
        int $status = Response::HTTP_OK,
    ): Response {
        $question = $this->reportManager->findQuestionForStudent($actor, Uuid::fromString($detail->id));
        $canReport = $detail->answered && !$detail->moderated && null !== $question;
        $alreadyReported = $canReport && $this->reportManager->alreadyReported($actor, $question, QnaContentReportTarget::Answer);

        return $this->render('student/qna/show.html.twig', [
            'detail' => $detail,
            'can_report' => $canReport,
            'already_reported' => $alreadyReported,
            'report_reasons' => QnaContentReportReason::cases(),
            'report_error' => $reportError,
            'csrf_report_id' => self::CSRF_REPORT_PREFIX.$detail->id,
            'note_max' => 500,
        ], new Response(status: $status));
    }

    private function requireActiveStudent(): User|Response
    {
        $sessionUser = $this->getUser();
        if (!$sessionUser instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $fresh = $this->freshUsers->findFreshLockedUser($sessionUser->getId(), LockMode::NONE);
        if (!$fresh instanceof User
            || !$this->activeUsers->isActiveAndVerified($fresh)
            || !\in_array(UserRole::Student->value, $fresh->getRoles(), true)
        ) {
            throw new AccessDeniedHttpException('Bu sayfa için yetkiniz yok.');
        }

        $profile = $this->profiles->findForUser($fresh);
        if (null === $profile || !$profile->isOnboardingCompleted()) {
            return $this->redirectToRoute('app_student_onboarding');
        }

        return $fresh;
    }
}
