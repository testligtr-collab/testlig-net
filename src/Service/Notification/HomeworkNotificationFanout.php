<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\HomeworkAssignment;
use App\Entity\HomeworkEvaluation;
use App\Entity\HomeworkRecipient;
use App\Enum\NotificationType;
use App\Repository\HomeworkRecipientRepository;

final class HomeworkNotificationFanout
{
    public function __construct(
        private readonly HomeworkRecipientRepository $recipients,
        private readonly NotificationPublisher $publisher,
    ) {
    }

    public function afterAssign(HomeworkAssignment $assignment): void
    {
        /** @var list<HomeworkRecipient> $recipients */
        $recipients = $this->recipients->findBy(['assignment' => $assignment], ['id' => 'ASC']);
        foreach ($recipients as $recipient) {
            $user = $recipient->getStudentUser();
            $this->publisher->publish(
                $user,
                NotificationType::HomeworkAssigned,
                'Yeni ödev',
                'Sınıfına yeni bir ödev atandı.',
                'homework_assignment',
                $assignment->getId(),
                'app_student_homework_show',
                ['id' => $assignment->getId()->toRfc4122()],
                \sprintf('homework_assigned:%s:%s', $assignment->getId()->toRfc4122(), $user->getId()->toRfc4122()),
            );
        }
    }

    public function afterEvaluate(HomeworkEvaluation $evaluation): void
    {
        $submission = $evaluation->getSubmission();
        $assignment = $submission->getAssignment();
        $this->publisher->publish(
            $submission->getStudentUser(),
            NotificationType::HomeworkEvaluated,
            'Ödevin incelendi',
            'Ödevin öğretmenin tarafından incelendi.',
            'homework_evaluation',
            $evaluation->getId(),
            'app_student_homework_show',
            ['id' => $assignment->getId()->toRfc4122()],
            'homework_evaluated:'.$evaluation->getId()->toRfc4122(),
        );
    }
}
