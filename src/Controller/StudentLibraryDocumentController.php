<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\LearningContent\Document\LearningDocumentResponse;
use App\Service\DocumentLibraryQuery;
use App\Service\StudentProfileManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_STUDENT')]
final class StudentLibraryDocumentController extends AbstractController
{
    public function __construct(
        private readonly StudentProfileManager $profiles,
        private readonly DocumentLibraryQuery $library,
        private readonly LearningDocumentResponse $responses,
    ) {
    }

    #[Route('/ogrenci/kutuphane/dokuman/{reference}', name: 'app_student_library_document', methods: ['GET'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function open(string $reference): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $profile = $this->profiles->findForUser($user);
        if (null === $profile || !$profile->isOnboardingCompleted()) {
            return $this->redirectToRoute('app_student_onboarding');
        }
        $item = $this->library->servableForStudent($user, $profile->getGradeLevel(), $reference);
        if (null === $item) {
            throw new NotFoundHttpException();
        }

        return $this->responses->inline($item->getDocumentAsset());
    }
}
