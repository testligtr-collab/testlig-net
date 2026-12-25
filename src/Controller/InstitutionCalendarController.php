<?php

declare(strict_types=1);

namespace App\Controller;

use App\Calendar\InstitutionCalendarException;
use App\Calendar\InstitutionCalendarManager;
use App\Entity\Institution;
use App\Entity\User;
use App\Enum\InstitutionEventKind;
use App\Service\InstitutionWorkspaceGate;
use App\Service\StudentProfileManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Görev 89: institution leadership writes the calendar; students and teachers read it.
 */
#[IsGranted('ROLE_USER')]
final class InstitutionCalendarController extends AbstractController
{
    public function __construct(
        private readonly InstitutionCalendarManager $calendar,
        private readonly InstitutionWorkspaceGate $gate,
        private readonly StudentProfileManager $profiles,
    ) {
    }

    #[Route('/kurum/takvim', name: 'app_institution_calendar', methods: ['GET', 'POST'])]
    public function manage(Request $request): Response
    {
        $institution = $this->institution();
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('institution_calendar', $request->request->getString('_token'))) {
                throw new AccessDeniedHttpException('Geçersiz istek.');
            }
            try {
                if ('' !== $request->request->getString('cancel')) {
                    $this->calendar->cancel($this->account(), $institution, $request->request->getString('cancel'));
                    $this->addFlash('success', 'Etkinlik iptal edildi.');
                } else {
                    $this->calendar->create(
                        $this->account(),
                        $institution,
                        $request->request->getString('classroom'),
                        $request->request->getString('kind'),
                        $request->request->getString('title'),
                        $request->request->getString('description'),
                        $request->request->getString('starts_on'),
                        $request->request->getString('ends_on'),
                    );
                    $this->addFlash('success', 'Etkinlik eklendi.');
                }
            } catch (InstitutionCalendarException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }

            return $this->redirectToRoute('app_institution_calendar');
        }

        $board = $this->calendar->forLeadership($institution);

        return $this->render('institution/calendar.html.twig', $this->frame([
            'upcoming' => $board['upcoming'],
            'past' => $board['past'],
            'classrooms' => $this->calendar->classroomChoices($institution),
            'kinds' => InstitutionEventKind::cases(),
        ]));
    }

    #[Route('/ogrenci/takvim', name: 'app_student_calendar', methods: ['GET'])]
    #[IsGranted('ROLE_STUDENT')]
    public function student(): Response
    {
        $user = $this->account();
        if (!$this->profiles->isOnboardingCompleted($user)) {
            return $this->redirectToRoute('app_student_onboarding');
        }

        return $this->render('student/calendar.html.twig', [
            'months' => $this->calendar->forStudent($user),
        ]);
    }

    #[Route('/ogretmen/takvim', name: 'app_teacher_calendar', methods: ['GET'])]
    public function teacher(): Response
    {
        $user = $this->account();
        if (!$this->calendar->teacherMayRead($user)) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }

        return $this->render('teacher/calendar.html.twig', [
            'months' => $this->calendar->forTeacher($user),
        ]);
    }

    private function institution(): Institution
    {
        $decision = $this->gate->resolve($this->account());
        if (InstitutionWorkspaceGate::PANEL !== $decision->outcome || null === $decision->selected) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }

        return $decision->selected->getInstitution();
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function frame(array $extra): array
    {
        $decision = $this->gate->resolve($this->account());
        $selected = $decision->selected;
        if (null === $selected) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }

        return $extra + [
            'nav' => 'calendar',
            'institution_name' => $selected->getInstitution()->getName(),
            'role_label' => InstitutionWorkspaceGate::roleLabel($selected->getRole()->value),
            'can_switch' => \count($decision->options) > 1,
            'options' => $decision->options,
        ];
    }

    private function account(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }

        return $user;
    }
}
