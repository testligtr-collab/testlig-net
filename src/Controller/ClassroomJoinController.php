<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\PersonalWorkspace\ClassroomJoinCodeManager;
use App\Service\PersonalWorkspace\PersonalWorkspaceException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Görev 83 PR T2: student joins a teacher's personal classroom with a code.
 * The link teachers share is /ogrenci/sinifa-katil?kod=ABC-234; a visitor signs in first
 * and comes back here.
 */
#[IsGranted('ROLE_STUDENT')]
final class ClassroomJoinController extends AbstractController
{
    public function __construct(private readonly ClassroomJoinCodeManager $codes)
    {
    }

    #[Route('/ogrenci/sinifa-katil', name: 'app_student_classroom_join', methods: ['GET', 'POST'])]
    public function join(Request $request): Response
    {
        $student = $this->getUser();
        if (!$student instanceof User) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }
        $code = ClassroomJoinCodeManager::normalize($request->isMethod('POST') ? $request->request->getString('kod') : $request->query->getString('kod'));
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('student_classroom_join', $request->request->getString('_token'))) {
                throw new AccessDeniedHttpException('Geçersiz istek.');
            }
            try {
                $classroom = $this->codes->join($student, $code, (string) $request->getClientIp());
                $this->addFlash('success', \sprintf('%s sınıfına katıldın. Öğretmeninin verdiği testler "Testlerim"de görünür.', $classroom->getName()));

                return $this->redirectToRoute('app_student_tests');
            } catch (PersonalWorkspaceException $exception) {
                $error = $exception->getMessage();
            }
        }
        $preview = '' !== $code ? $this->codes->preview($code) : null;

        return $this->render('student/classroom_join.html.twig', [
            'code' => '' !== $code ? ClassroomJoinCodeManager::display($code) : '',
            'preview' => $preview,
            'error' => $error,
        ], new Response(status: null === $error ? 200 : 422));
    }
}
