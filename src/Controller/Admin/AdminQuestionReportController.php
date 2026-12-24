<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Question;
use App\Entity\User;
use App\Enum\QuestionReportStatus;
use App\Question\Report\QuestionReportException;
use App\Question\Report\QuestionReportManager;
use App\Question\Report\QuestionReportView;
use App\Repository\QuestionReportRepository;
use App\Repository\QuestionRepository;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Student reports on platform questions. Institution questions are reviewed by their institution.
 */
final class AdminQuestionReportController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly QuestionReportRepository $reports,
        private readonly QuestionRepository $questions,
        private readonly QuestionReportManager $manager,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/sorular/bildirimler', name: 'app_admin_question_reports', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_QUESTION_VIEW)]
    public function index(): Response
    {
        $this->assertReviewer($this->requireActorUser());

        return $this->renderAdmin('admin/questions/reports.html.twig', [
            'groups' => QuestionReportView::groups($this->reports->openForPlatform()),
        ]);
    }

    #[Route('/yonetim/sorular/{id}/bildirimleri-kapat', name: 'app_admin_question_reports_close', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['POST'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_QUESTION_VIEW)]
    public function close(Request $request, string $id): Response
    {
        $actor = $this->requireActorUser();
        $this->assertReviewer($actor);
        if (!$this->isCsrfTokenValid('question_report_close', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        $question = Uuid::isValid($id) ? $this->questions->find(Uuid::fromString($id)) : null;
        if (!$question instanceof Question) {
            throw new NotFoundHttpException();
        }
        $status = 'dismiss' === $request->request->getString('outcome') ? QuestionReportStatus::Dismissed : QuestionReportStatus::Resolved;
        try {
            $this->manager->closeAll($actor, $question, null, $status);
            $this->addFlash('success', 'Bildirimler kapatıldı.');
        } catch (QuestionReportException) {
            throw new NotFoundHttpException();
        }

        $redirect = $this->redirectToRoute('app_admin_question_reports', [], Response::HTTP_SEE_OTHER);
        $this->applyNoStore($redirect);

        return $redirect;
    }

    private function assertReviewer(User $actor): void
    {
        $roles = $actor->getRoles();
        foreach (['ROLE_SUPER_ADMIN', 'ROLE_ADMIN', 'ROLE_MODERATOR', 'ROLE_HEAD_TEACHER', 'ROLE_EXPERT_TEACHER'] as $role) {
            if (\in_array($role, $roles, true)) {
                return;
            }
        }
        throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
    }
}
