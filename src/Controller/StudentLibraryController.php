<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Learning\StudentMediaLibrary;
use App\Service\StudentProfileManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * M19/M20 "Kütüphanem": the student's documents and videos from their grade's lessons.
 */
final class StudentLibraryController extends AbstractController
{
    public function __construct(
        private readonly StudentMediaLibrary $library,
        private readonly StudentProfileManager $profiles,
    ) {
    }

    #[Route('/ogrenci/kutuphane', name: 'app_student_library', methods: ['GET'])]
    #[IsGranted('ROLE_STUDENT')]
    public function __invoke(Request $request): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $profile = $this->profiles->findForUser($user);
        if (null === $profile || !$profile->isOnboardingCompleted()) {
            return $this->redirectToRoute('app_student_onboarding');
        }
        $subject = mb_substr(trim($request->query->getString('ders')), 0, 120);
        $type = $request->query->getString('tur');
        $type = \in_array($type, [StudentMediaLibrary::TYPE_DOCUMENT, StudentMediaLibrary::TYPE_VIDEO], true) ? $type : '';

        $response = $this->render('student/library.html.twig', [
            'library' => $this->library->forStudent($user, $profile->getGradeLevel(), '' === $subject ? null : $subject, '' === $type ? null : $type),
            'subject' => $subject,
            'type' => $type,
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
