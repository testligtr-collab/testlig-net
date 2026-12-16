<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\QnaAnswer;
use App\Enum\NotificationType;

final class QnaNotificationFanout
{
    public function __construct(private readonly NotificationPublisher $publisher)
    {
    }

    public function afterAnswer(QnaAnswer $answer): void
    {
        $question = $answer->getQuestion();
        $this->publisher->publish(
            $question->getStudent(),
            NotificationType::QnaAnswered,
            'Sorun yanıtlandı',
            'Soru-cevap alanındaki sorun uzman tarafından yanıtlandı.',
            'qna_answer',
            $answer->getId(),
            'app_student_qna_show',
            ['id' => $question->getId()->toRfc4122()],
            'qna_answered:'.$answer->getId()->toRfc4122(),
        );
    }
}
