<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\DocumentLibraryStatus;
use App\Exception\DocumentLibraryException;
use App\Http\LenientInt;
use App\LearningContent\Document\LearningDocumentResponse;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\DocumentLibraryManager;
use App\Service\DocumentLibraryQuery;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class AdminDocumentLibraryController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly DocumentLibraryManager $library,
        private readonly DocumentLibraryQuery $query,
        private readonly LearningDocumentResponse $responses,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/bolum/dokuman-kuyrugu', name: 'app_admin_document_library', methods: ['GET'])]
    #[IsGranted(AdminPermission::ADMIN_SHELL_ACCESS)]
    public function index(Request $request): Response
    {
        $actor = $this->requireActorUser();
        if (!$this->library->canReview($actor)) {
            throw new NotFoundHttpException();
        }
        $subject = $request->query->getString('ders');
        $grade = LenientInt::get($request->query, 'sinif');
        $topic = $request->query->getString('konu');
        $statusRaw = $request->query->getString('durum');
        $status = DocumentLibraryStatus::tryFrom($statusRaw);

        return $this->renderAdmin('admin/documents/review.html.twig', [
            'rows' => $this->query->adminRows($actor, '' === $subject ? null : $subject, $grade > 0 ? $grade : null, '' === $topic ? null : $topic, $status),
            'choices' => $this->query->formChoices(),
            'filter_subject' => $subject,
            'filter_grade' => $grade,
            'filter_topic' => $topic,
            'filter_status' => $statusRaw,
        ]);
    }

    #[Route('/yonetim/bolum/dokuman-kuyrugu/{reference}/pdf-onay', name: 'app_admin_document_library_approve', methods: ['POST'], requirements: ['reference' => '[0-9a-f]{20}'])]
    #[IsGranted(AdminPermission::ADMIN_SHELL_ACCESS)]
    public function approve(Request $request, string $reference): Response
    {
        $this->assertCsrf($request, 'admin_document_library_approve');
        try {
            $this->library->approvePdf($this->requireActorUser(), $reference);
            $this->addFlash('success', 'PDF kullanıma hazır.');
        } catch (DocumentLibraryException $exception) {
            $this->flashLibrary($exception);
        }

        return $this->redirectToRoute('app_admin_document_library');
    }

    #[Route('/yonetim/bolum/dokuman-kuyrugu/{reference}/yayin', name: 'app_admin_document_library_publish', methods: ['POST'], requirements: ['reference' => '[0-9a-f]{20}'])]
    #[IsGranted(AdminPermission::ADMIN_SHELL_ACCESS)]
    public function publish(Request $request, string $reference): Response
    {
        $this->assertCsrf($request, 'admin_document_library_publish');
        try {
            $this->library->publish($this->requireActorUser(), $reference);
            $this->addFlash('success', 'Doküman yayımlandı.');
        } catch (DocumentLibraryException $exception) {
            $this->flashLibrary($exception);
        }

        return $this->redirectToRoute('app_admin_document_library');
    }

    #[Route('/yonetim/bolum/dokuman-kuyrugu/{reference}/pdf', name: 'app_admin_document_library_preview', methods: ['GET'], requirements: ['reference' => '[0-9a-f]{20}'])]
    #[IsGranted(AdminPermission::ADMIN_SHELL_ACCESS)]
    public function preview(string $reference): Response
    {
        $actor = $this->requireActorUser();
        try {
            $item = $this->library->requireReviewItem($actor, $reference);

            return $this->responses->inline($this->library->readableAsset($actor, $item));
        } catch (DocumentLibraryException) {
            throw new NotFoundHttpException();
        }
    }

    private function assertCsrf(Request $request, string $intent): void
    {
        if (!$this->isCsrfTokenValid($intent, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
    }

    private function flashLibrary(DocumentLibraryException $exception): void
    {
        if ('not_found' === $exception->getMessage()) {
            throw new NotFoundHttpException();
        }
        $this->addFlash('error', $exception->getMessage());
    }
}
