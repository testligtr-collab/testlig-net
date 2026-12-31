<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\TeacherClassPost;
use App\Entity\User;
use App\TeacherContent\TeacherClassPostException;
use App\TeacherContent\TeacherClassPostManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Sınıfım için içerik" (Hüseyin, 31.12.2026): the teacher's own video links and lesson notes for
 * the classes of their personal workspace, published without a second publisher.
 */
final class TeacherClassPostController extends AbstractController
{
    public function __construct(private readonly TeacherClassPostManager $posts)
    {
    }

    #[Route('/ogretmen/sinif-icerikleri', name: 'app_teacher_class_posts', methods: ['GET'])]
    public function index(): Response
    {
        $teacher = $this->teacher();

        return $this->render('teacher/class_posts.html.twig', [
            'has_workspace' => null !== $this->posts->workspaceFor($teacher),
            'classrooms' => $this->posts->classroomsFor($teacher),
            'rows' => $this->posts->teacherRows($teacher),
            'kind_video' => TeacherClassPost::KIND_VIDEO,
            'kind_note' => TeacherClassPost::KIND_NOTE,
        ]);
    }

    #[Route('/ogretmen/sinif-icerikleri', name: 'app_teacher_class_posts_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $teacher = $this->teacher();
        if (!$this->isCsrfTokenValid('teacher_class_post', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        try {
            $this->posts->create(
                $teacher,
                $request->request->getString('tur'),
                $request->request->getString('baslik'),
                $request->request->getString('video'),
                $request->request->getString('metin'),
                array_values(array_filter($request->request->all('siniflar'), 'is_string')),
            );
            $this->addFlash('success', 'İçerik yayınlandı. Seçtiğin sınıfların öğrencileri “Öğretmeninden” sayfasında görür.');
        } catch (TeacherClassPostException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_teacher_class_posts', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/ogretmen/sinif-icerikleri/{id}/kaldir', name: 'app_teacher_class_posts_remove', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function remove(Request $request, string $id): Response
    {
        $teacher = $this->teacher();
        if (!$this->isCsrfTokenValid('teacher_class_post_remove', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        try {
            $this->posts->remove($teacher, $id);
            $this->addFlash('success', 'İçerik kaldırıldı.');
        } catch (TeacherClassPostException) {
            throw $this->createNotFoundException();
        }

        return $this->redirectToRoute('app_teacher_class_posts', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/ogrenci/ogretmeninden', name: 'app_student_teacher_posts', methods: ['GET'])]
    public function student(): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$this->isGranted('ROLE_STUDENT')) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }

        return $this->render('student/teacher_posts.html.twig', ['rows' => $this->posts->studentRows($user)]);
    }

    private function teacher(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$this->isGranted('ROLE_TEACHER')) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }

        return $user;
    }
}
