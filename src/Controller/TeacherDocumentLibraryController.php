<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Exception\DocumentLibraryException;
use App\Http\LenientInt;
use App\LearningContent\Document\LearningDocumentResponse;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\DocumentLibraryManager;
use App\Service\DocumentLibraryQuery;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/ogretmen/dokumanlar')]
#[IsGranted('ROLE_USER')]
final class TeacherDocumentLibraryController extends AbstractController
{
    public function __construct(
        private readonly DocumentLibraryManager $library,
        private readonly DocumentLibraryQuery $query,
        private readonly LearningDocumentResponse $responses,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
    ) {
    }

    #[Route('', name: 'app_teacher_documents', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $actor = $this->teacher();
        $subject = $request->query->getString('ders');
        $grade = LenientInt::get($request->query, 'sinif');
        $topic = $request->query->getString('konu');

        return $this->render('teacher/documents.html.twig', [
            'rows' => $this->query->teacherRows($actor, '' === $subject ? null : $subject, $grade > 0 ? $grade : null, '' === $topic ? null : $topic),
            'choices' => $this->query->formChoices(),
            'institutions' => $this->institutionChoices($actor),
            'upload_open' => $this->library->mayUpload(),
            'filter_subject' => $subject,
            'filter_grade' => $grade,
            'filter_topic' => $topic,
        ]);
    }

    #[Route('', name: 'app_teacher_documents_upload', methods: ['POST'])]
    public function upload(Request $request): Response
    {
        $actor = $this->teacher();
        if (!$this->isCsrfTokenValid('teacher_document_upload', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        $file = $request->files->get('pdf');
        if (!$file instanceof UploadedFile) {
            $this->addFlash('error', 'PDF dosyası seçin.');

            return $this->redirectToRoute('app_teacher_documents');
        }
        try {
            $this->library->submit(
                $actor,
                $request->request->getString('baslik'),
                $request->request->getString('ders'),
                LenientInt::get($request->request, 'sinif'),
                $request->request->getString('konu'),
                $request->request->getString('kurum') ?: null,
                $file,
            );
            $this->addFlash('success', 'Doküman incelemeye gönderildi.');
        } catch (DocumentLibraryException $exception) {
            if ('not_found' === $exception->getMessage()) {
                throw new NotFoundHttpException();
            }
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_teacher_documents');
    }

    #[Route('/{reference}/pdf', name: 'app_teacher_document_pdf', methods: ['GET'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function preview(string $reference): Response
    {
        $actor = $this->teacher();
        try {
            $item = $this->library->requireOwned($actor, $reference);

            return $this->responses->inline($this->library->readableAsset($actor, $item));
        } catch (DocumentLibraryException) {
            throw new NotFoundHttpException();
        }
    }

    private function teacher(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$this->activeUsers->isActiveAndVerified($user) || !$this->library->canUseTeacherLibrary($user)) {
            throw new NotFoundHttpException();
        }

        return $user;
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private function institutionChoices(User $actor): array
    {
        $rows = [];
        foreach ($this->library->teacherInstitutions($actor) as $institution) {
            $rows[] = ['id' => $institution->getId()->toRfc4122(), 'name' => $institution->getName()];
        }

        return $rows;
    }
}
