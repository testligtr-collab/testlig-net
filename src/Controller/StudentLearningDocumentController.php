<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Exception\LearningContentException;
use App\Learning\StudentDocumentReadTracker;
use App\LearningContent\Document\LearningDocumentResponse;
use App\Service\StudentProfileManager;
use App\Service\StudentTopicContentQuery;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/ogrenci/dersler')]
#[IsGranted('ROLE_STUDENT')]
final class StudentLearningDocumentController extends AbstractController
{
    public function __construct(
        private readonly StudentProfileManager $profiles,
        private readonly StudentTopicContentQuery $topicContent,
        private readonly LearningDocumentResponse $documents,
        private readonly StudentDocumentReadTracker $reads,
    ) {
    }

    #[Route('/{subjectSlug}/{unitSlug}/{topicSlug}/{lessonSlug}/pdf/{index}', name: 'app_student_learning_document', methods: ['GET'], requirements: [
        'subjectSlug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
        'unitSlug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
        'topicSlug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
        'lessonSlug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
        'index' => '\d+',
    ])]
    public function open(
        Request $request,
        string $subjectSlug,
        string $unitSlug,
        string $topicSlug,
        string $lessonSlug,
        int $index,
    ): Response {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $profile = $this->profiles->findForUser($user);
        if (null === $profile || !$profile->isOnboardingCompleted()) {
            return $this->redirectToRoute('app_student_onboarding');
        }

        try {
            $asset = $this->topicContent->findServableDocument(
                $profile->getGradeLevel(),
                $subjectSlug,
                $unitSlug,
                $topicSlug,
                $lessonSlug,
                $index,
                $user,
            );
            if (null === $asset) {
                throw new NotFoundHttpException();
            }

            // ?indir=1 serves the same PDF as a download so the parent summary can tell "okudu" from "indirdi".
            $download = '1' === $request->query->get('indir');
            $this->reads->record($user, $asset, $download);
            $response = $this->documents->inline($asset);
            if ($download) {
                $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $asset->getOriginalName());
            }

            return $response;
        } catch (LearningContentException) {
            throw new NotFoundHttpException();
        }
    }
}
