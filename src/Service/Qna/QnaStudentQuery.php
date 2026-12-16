<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Dto\QnaStudentQuestionDetail;
use App\Dto\QnaStudentQuestionSummary;
use App\Entity\QnaAnswer;
use App\Entity\QnaQuestion;
use App\Entity\User;
use App\Enum\QnaQuestionStatus;
use App\Enum\QnaQuestionVisibility;
use App\Repository\QnaAnswerRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Ownership-scoped read queries for student Q&A list and detail views.
 * Never leaks hidden question text, hidden answer text, or admin moderation reasons.
 */
final class QnaStudentQuery
{
    private const MODERATED_STATUS_LABEL = 'Moderasyona alındı';
    private const MODERATED_LIST_EXCERPT = 'Bu kayıt moderasyon incelemesinde olduğu için içerik gizlenmiştir.';
    private const MODERATED_DETAIL_NOTICE = 'Bu soru kaydı moderasyon nedeniyle geçici olarak gizlenmiştir. Soru ve varsa yanıt metni bu ekranda gösterilmez.';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly QnaAnswerRepository $answers,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * @return list<QnaStudentQuestionSummary>
     */
    public function listForStudent(User $student): array
    {
        /** @var list<QnaQuestion> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('q', 'cs', 'cu', 'ct')
            ->from(QnaQuestion::class, 'q')
            ->innerJoin('q.catalogSubject', 'cs')
            ->innerJoin('q.catalogUnit', 'cu')
            ->innerJoin('q.catalogTopic', 'ct')
            ->andWhere('IDENTITY(q.student) = :studentId')
            ->setParameter('studentId', $student->getId(), 'uuid')
            ->orderBy('q.createdAt', 'DESC')
            ->addOrderBy('q.id', 'DESC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        $summaries = [];
        foreach ($rows as $row) {
            $hidden = QnaQuestionVisibility::Hidden === $row->getVisibility();
            $status = $row->getStatus();

            $summaries[] = new QnaStudentQuestionSummary(
                $row->getId()->toRfc4122(),
                $row->getCatalogSubject()->getName(),
                $row->getCatalogUnit()->getName(),
                $row->getCatalogTopic()->getName(),
                \sprintf(
                    '%s · %s · %s',
                    $row->getCatalogSubject()->getName(),
                    $row->getCatalogUnit()->getName(),
                    $row->getCatalogTopic()->getName(),
                ),
                $hidden ? 'moderated' : $status->tone(),
                $hidden ? self::MODERATED_STATUS_LABEL : $status->label(),
                $hidden ? self::MODERATED_LIST_EXCERPT : QnaText::excerpt($row->getQuestionText()),
                QnaText::formatIstanbul($row->getCreatedAt()),
                $hidden ? 'Durumu gör' : (QnaQuestionStatus::Answered === $status ? 'Yanıtı gör' : 'Detayı gör'),
                $hidden,
            );
        }

        return $summaries;
    }

    public function detailForStudent(User $student, Uuid $questionId): ?QnaStudentQuestionDetail
    {
        /** @var QnaQuestion|null $question */
        $question = $this->entityManager->createQueryBuilder()
            ->select('q', 'cs', 'cu', 'ct')
            ->from(QnaQuestion::class, 'q')
            ->innerJoin('q.catalogSubject', 'cs')
            ->innerJoin('q.catalogUnit', 'cu')
            ->innerJoin('q.catalogTopic', 'ct')
            ->andWhere('q.id = :id')
            ->andWhere('IDENTITY(q.student) = :studentId')
            ->setParameter('id', $questionId, 'uuid')
            ->setParameter('studentId', $student->getId(), 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        if (!$question instanceof QnaQuestion) {
            return null;
        }

        $subject = $question->getCatalogSubject();
        $unit = $question->getCatalogUnit();
        $topic = $question->getCatalogTopic();
        $topicHref = $this->urls->generate('app_student_course_topic', [
            'subjectSlug' => $subject->getSlug(),
            'unitSlug' => $unit->getSlug(),
            'topicSlug' => $topic->getSlug(),
        ]);
        $createdAtLocal = QnaText::formatIstanbul($question->getCreatedAt());

        if (QnaQuestionVisibility::Hidden === $question->getVisibility()) {
            return new QnaStudentQuestionDetail(
                $question->getId()->toRfc4122(),
                $question->getGradeLevel()->value,
                $subject->getName(),
                $unit->getName(),
                $topic->getName(),
                $topicHref,
                'moderated',
                self::MODERATED_STATUS_LABEL,
                false,
                null,
                $createdAtLocal,
                null,
                null,
                true,
                self::MODERATED_DETAIL_NOTICE,
            );
        }

        $answer = $this->answers->findOneByQuestion($question);
        $status = $question->getStatus();

        return new QnaStudentQuestionDetail(
            $question->getId()->toRfc4122(),
            $question->getGradeLevel()->value,
            $subject->getName(),
            $unit->getName(),
            $topic->getName(),
            $topicHref,
            $status->tone(),
            $status->label(),
            QnaQuestionStatus::Answered === $status && $answer instanceof QnaAnswer,
            $question->getQuestionText(),
            $createdAtLocal,
            $answer?->getAnswerText(),
            $answer instanceof QnaAnswer ? QnaText::formatIstanbul($answer->getCreatedAt()) : null,
            false,
            null,
        );
    }
}
