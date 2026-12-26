<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\Institution;
use App\Entity\InstitutionApplication;
use App\Entity\InstitutionMembership;
use App\Entity\TeacherApplication;
use App\Enum\InstitutionMembershipRole;
use App\Enum\InstitutionMembershipStatus;
use App\Enum\NotificationType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * M01 başvuru: tells the applicant what happened to their teacher or institution application.
 * Delivered as an in-app notification (and in the daily e-mail summary for those who opted in).
 * The text carries no reviewer note; it only says the outcome and the next step.
 */
final class OnboardingDecisionNotifier
{
    public function __construct(
        private readonly NotificationPublisher $publisher,
        private readonly EntityManagerInterface $entityManager,
        private readonly \Psr\Log\LoggerInterface $logger,
    ) {
    }

    /**
     * The decision is already saved; a failed notification must not undo or hide it.
     *
     * @param \Closure(): mixed $send
     */
    private function safely(\Closure $send): void
    {
        try {
            $send();
        } catch (\Throwable $exception) {
            $this->logger->warning('onboarding_decision_notification_failed', ['exception_class' => $exception::class]);
        }
    }

    public function teacherRoleGranted(TeacherApplication $application): void
    {
        $this->safely(fn () => $this->publisher->deliver(
            $application->getUser(),
            NotificationType::ApplicationDecided,
            'Öğretmen başvurun onaylandı',
            'Öğretmen hesabın açıldı. Çıkış yapıp yeniden girince öğretmen paneline ulaşabilirsin.',
            'teacher_application',
            $application->getId(),
            null,
            null,
            'teacher_application_granted:'.$application->getId()->toRfc4122(),
        ));
    }

    public function teacherRejected(TeacherApplication $application): void
    {
        $this->safely(fn () => $this->publisher->deliver(
            $application->getUser(),
            NotificationType::ApplicationDecided,
            'Öğretmen başvurun sonuçlandı',
            'Başvurun bu haliyle onaylanmadı. Ayrıntı başvuru sayfanda.',
            'teacher_application',
            $application->getId(),
            'app_teacher_application',
            [],
            'teacher_application_rejected:'.$application->getId()->toRfc4122(),
        ));
    }

    public function institutionApproved(InstitutionApplication $application): void
    {
        $this->safely(fn () => $this->publisher->deliver(
            $application->getUser(),
            NotificationType::ApplicationDecided,
            'Kurum başvurun onaylandı',
            'Kurumun hazırlanıyor. Etkinleştirildiğinde ayrıca haber vereceğiz.',
            'institution_application',
            $application->getId(),
            'app_institution_application',
            [],
            'institution_application_approved:'.$application->getId()->toRfc4122(),
        ));
    }

    public function institutionRejected(InstitutionApplication $application): void
    {
        $this->safely(fn () => $this->publisher->deliver(
            $application->getUser(),
            NotificationType::ApplicationDecided,
            'Kurum başvurun sonuçlandı',
            'Başvurun bu haliyle onaylanmadı. Ayrıntı başvuru sayfanda.',
            'institution_application',
            $application->getId(),
            'app_institution_application',
            [],
            'institution_application_rejected:'.$application->getId()->toRfc4122(),
        ));
    }

    /**
     * The institution became active: its owners can start using the institution panel.
     */
    public function institutionActivated(Institution $institution): void
    {
        /** @var list<InstitutionMembership> $owners */
        $owners = $this->entityManager->getRepository(InstitutionMembership::class)->findBy([
            'institution' => $institution,
            'role' => InstitutionMembershipRole::Owner,
            'status' => InstitutionMembershipStatus::Active,
        ]);
        foreach ($owners as $owner) {
            $this->safely(fn () => $this->publisher->deliver(
                $owner->getUser(),
                NotificationType::ApplicationDecided,
                'Kurumun etkinleştirildi',
                $institution->getName().' artık kullanıma açık. Kurum panelinden sınıflarını ve öğretmenlerini ekleyebilirsin.',
                'institution',
                $institution->getId(),
                null,
                null,
                'institution_activated:'.$institution->getId()->toRfc4122().':'.$owner->getUser()->getId()->toRfc4122().':'.$institution->getUpdatedAt()->format('U'),
            ));
        }
    }
}
