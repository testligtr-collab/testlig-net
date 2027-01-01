<?php

declare(strict_types=1);

namespace App\Controller;

use App\Announcement\AnnouncementException;
use App\Announcement\AnnouncementManager;
use App\Entity\Institution;
use App\Entity\User;
use App\Enum\AnnouncementAudience;
use App\Http\LenientInt;
use App\Service\InstitutionWorkspaceGate;
use App\Service\StudentProfileManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * M25: institution leadership publishes announcements; students and teachers read them.
 */
#[IsGranted('ROLE_USER')]
final class AnnouncementController extends AbstractController
{
    public function __construct(
        private readonly AnnouncementManager $announcements,
        private readonly InstitutionWorkspaceGate $gate,
        private readonly StudentProfileManager $profiles,
        private readonly \App\Service\Notification\AnnouncementNotificationFanout $notificationFanout,
        private readonly \Psr\Log\LoggerInterface $logger,
    ) {
    }

    #[Route('/kurum/duyurular', name: 'app_institution_announcements', methods: ['GET', 'POST'])]
    public function manage(Request $request): Response
    {
        $institution = $this->institution();
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('institution_announcement', $request->request->getString('_token'))) {
                throw new AccessDeniedHttpException('Geçersiz istek.');
            }
            try {
                if ('' !== $request->request->getString('archive')) {
                    $this->announcements->archive($this->account(), $institution, $request->request->getString('archive'));
                    $this->addFlash('success', 'Duyuru kaldırıldı.');
                } else {
                    $announcement = $this->announcements->publish(
                        $this->account(),
                        $institution,
                        $request->request->getString('classroom'),
                        $request->request->getString('audience'),
                        $request->request->getString('title'),
                        $request->request->getString('body'),
                        LenientInt::get($request->request, 'days', 30),
                    );
                    try {
                        $this->notificationFanout->afterPublish($announcement);
                    } catch (\Throwable $exception) {
                        $this->logger->error('Announcement notification fan-out failed.', ['announcement_id' => $announcement->getId()->toRfc4122(), 'exception' => $exception]);
                    }
                    $this->addFlash('success', 'Duyuru yayımlandı.');
                }
            } catch (AnnouncementException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }

            return $this->redirectToRoute('app_institution_announcements');
        }

        return $this->render('institution/announcements.html.twig', $this->frame([
            'rows' => $this->announcements->forInstitution($institution),
            'classrooms' => $this->announcements->classroomChoices($institution),
            'audiences' => AnnouncementAudience::cases(),
            'now' => new \DateTimeImmutable(),
        ]));
    }

    #[Route('/ogrenci/duyurular', name: 'app_student_announcements', methods: ['GET'])]
    #[IsGranted('ROLE_STUDENT')]
    public function student(): Response
    {
        $user = $this->account();
        if (!$this->profiles->isOnboardingCompleted($user)) {
            return $this->redirectToRoute('app_student_onboarding');
        }

        return $this->render('student/announcements.html.twig', ['announcements' => $this->announcements->forReader($user)]);
    }

    #[Route('/ogretmen/duyurular', name: 'app_teacher_announcements', methods: ['GET'])]
    public function teacher(): Response
    {
        return $this->render('teacher/announcements.html.twig', ['announcements' => $this->announcements->forReader($this->account())]);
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
            'nav' => 'announcements',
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
