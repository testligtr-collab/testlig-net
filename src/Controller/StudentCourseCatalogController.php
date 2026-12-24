<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Enum\GradeLevel;
use App\Learning\StudentTopicProgressTracker;
use App\Service\Qna\QnaStudentTopicResolver;
use App\Service\StudentCatalogQuery;
use App\Service\StudentProfileManager;
use App\Service\StudentTopicContentQuery;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/ogrenci/dersler')]
#[IsGranted('ROLE_STUDENT')]
final class StudentCourseCatalogController extends AbstractController
{
    public function __construct(
        private readonly StudentProfileManager $profiles,
        private readonly StudentCatalogQuery $catalog,
        private readonly StudentTopicContentQuery $topicContent,
        private readonly QnaStudentTopicResolver $qnaTopics,
        private readonly StudentTopicProgressTracker $progress,
    ) {
    }

    #[Route('', name: 'app_student_courses', methods: ['GET'])]
    public function index(): Response
    {
        $grade = $this->resolveGradeLevel();
        if ($grade instanceof Response) {
            return $grade;
        }
        $subjects = $this->catalog->listPublishedSubjectsForGrade($grade);

        return $this->render('student/courses/index.html.twig', [
            'gradeLevel' => $grade,
            'subjects' => $subjects,
        ]);
    }

    #[Route('/{subjectSlug}', name: 'app_student_course_subject', methods: ['GET'], requirements: ['subjectSlug' => '[a-z0-9]+(?:-[a-z0-9]+)*'])]
    public function subject(string $subjectSlug): Response
    {
        $grade = $this->resolveGradeLevel();
        if ($grade instanceof Response) {
            return $grade;
        }
        $subject = $this->catalog->findPublishedSubjectForGrade($grade, $subjectSlug);
        $units = $this->catalog->listPublishedUnitsForGradeSubject($grade, $subjectSlug);
        if (null === $subject || null === $units) {
            throw new NotFoundHttpException();
        }

        return $this->render('student/courses/subject.html.twig', [
            'gradeLevel' => $grade,
            'subject' => $subject,
            'units' => $units,
        ]);
    }

    #[Route('/{subjectSlug}/{unitSlug}', name: 'app_student_course_unit', methods: ['GET'], requirements: [
        'subjectSlug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
        'unitSlug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
    ])]
    public function unit(string $subjectSlug, string $unitSlug): Response
    {
        $grade = $this->resolveGradeLevel();
        if ($grade instanceof Response) {
            return $grade;
        }
        $detail = $this->catalog->getPublishedUnitDetail($grade, $subjectSlug, $unitSlug);
        if (null === $detail) {
            throw new NotFoundHttpException();
        }

        $user = $this->getUser();
        \assert($user instanceof User);

        return $this->render('student/courses/unit.html.twig', [
            'gradeLevel' => $grade,
            'subject' => $detail['subject'],
            'unit' => $detail['unit'],
            'topics' => $detail['topics'],
            'progress' => $this->progress->states($user, array_map(static fn ($topic): string => $topic->id, $detail['topics'])),
        ]);
    }

    #[Route('/{subjectSlug}/{unitSlug}/{topicSlug}', name: 'app_student_course_topic', methods: ['GET'], requirements: [
        'subjectSlug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
        'unitSlug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
        'topicSlug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
    ])]
    public function topic(string $subjectSlug, string $unitSlug, string $topicSlug): Response
    {
        $grade = $this->resolveGradeLevel();
        if ($grade instanceof Response) {
            return $grade;
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $detail = $this->topicContent->getPublishedTopicDetail(
            $grade,
            $subjectSlug,
            $unitSlug,
            $topicSlug,
            $user,
        );
        if (null === $detail) {
            throw new NotFoundHttpException();
        }
        $this->progress->seen($user, $detail);

        return $this->render('student/courses/topic.html.twig', [
            'completed' => $this->progress->states($user, [$detail->topic->id])[$detail->topic->id] ?? false,
            'gradeLevel' => $grade,
            'subject' => $detail->subject,
            'unit' => $detail->unit,
            'topic' => $detail->topic,
            'lessons' => $detail->lessons,
            'practiceTests' => $detail->practiceTests,
            'qna_ask_url' => $this->qnaTopics->canStudentAskOnTopic($user, $subjectSlug, $unitSlug, $topicSlug)
                ? $this->generateUrl('app_student_qna_new', [
                    'ders' => $detail->subject->slug,
                    'unite' => $detail->unit->slug,
                    'konu' => $detail->topic->slug,
                ])
                : null,
        ]);
    }

    #[Route('/{subjectSlug}/{unitSlug}/{topicSlug}/tamamla', name: 'app_student_course_topic_complete', methods: ['POST'], requirements: [
        'subjectSlug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
        'unitSlug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
        'topicSlug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
    ])]
    public function completeTopic(Request $request, string $subjectSlug, string $unitSlug, string $topicSlug): Response
    {
        $grade = $this->resolveGradeLevel();
        if ($grade instanceof Response) {
            return $grade;
        }
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->isCsrfTokenValid('student_topic_complete', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        $detail = $this->topicContent->getPublishedTopicDetail($grade, $subjectSlug, $unitSlug, $topicSlug, $user);
        if (null === $detail) {
            throw new NotFoundHttpException();
        }
        $completed = '1' === $request->request->getString('completed');
        $this->progress->setCompleted($user, $detail, $completed);
        $this->addFlash('success', $completed ? 'Konu bitirildi olarak işaretlendi.' : 'Konu yeniden açık.');

        return $this->redirectToRoute('app_student_course_topic', ['subjectSlug' => $subjectSlug, 'unitSlug' => $unitSlug, 'topicSlug' => $topicSlug]);
    }

    private function resolveGradeLevel(): GradeLevel|Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $profile = $this->profiles->findForUser($user);
        if (null === $profile || !$profile->isOnboardingCompleted()) {
            return $this->redirectToRoute('app_student_onboarding');
        }

        return $profile->getGradeLevel();
    }
}
