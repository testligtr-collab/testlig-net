<?php

declare(strict_types=1);

namespace App\Question\Pool;

use App\Entity\Assessment;
use App\Entity\AssessmentItem;
use App\Entity\AssessmentRevision;
use App\Entity\AssessmentSection;
use App\Entity\Question;
use App\Entity\QuestionRevision;
use App\Entity\User;
use App\Enum\AssessmentScope;
use App\Enum\AssessmentStatus;
use App\Enum\QuestionScope;
use App\Enum\QuestionStatus;
use App\Exception\AssessmentException;
use App\Repository\AssessmentRevisionRepository;
use App\Repository\QuestionRevisionRepository;
use App\Service\AssessmentManager;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * "Öğretmenin testini havuza kopyala" (Hüseyin, 31.12.2026). A published institution test becomes
 * a platform draft test. Its questions must be in the platform pool first:
 *   - a question whose text and options are already in the pool is reused ("zaten var"),
 *   - any other question is copied to the pool as a draft.
 * While some pool questions are still drafts, the test itself is not created yet: the admin
 * publishes those questions and copies the test again. A platform test with exactly the same
 * questions is reported as already existing.
 */
final class AssessmentPoolCopier
{
    public function __construct(
        private readonly QuestionPoolCopier $questions,
        private readonly AssessmentManager $assessments,
        private readonly AssessmentRevisionRepository $assessmentRevisions,
        private readonly QuestionRevisionRepository $questionRevisions,
        private readonly EntityManagerInterface $entityManager,
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return array{status: 'created'|'exists'|'waiting', assessment: ?Assessment, copied: int, reused: int, drafts: int}
     *
     * @throws QuestionPoolCopyException
     */
    public function copyToPlatform(User $actor, Assessment $source): array
    {
        if (!$this->questions->canCopy($actor)) {
            throw new QuestionPoolCopyException('Bu işlem yalnız süper admin içindir.');
        }
        if (AssessmentScope::Institution !== $source->getScope() || AssessmentStatus::Published !== $source->getStatus()) {
            throw new QuestionPoolCopyException('Yalnız yayımlanmış kurum testleri kopyalanır.');
        }
        $revision = $this->assessmentRevisions->findForAssessmentNumber($source, (int) $source->getPublishedRevisionNumber());
        if (!$revision instanceof AssessmentRevision) {
            throw new QuestionPoolCopyException('Testin yayımlanmış sürümü bulunamadı.');
        }
        /** @var list<AssessmentSection> $sections */
        $sections = $this->entityManager->getRepository(AssessmentSection::class)->findBy(['revision' => $revision], ['position' => 'ASC']);
        /** @var list<AssessmentItem> $items */
        $items = $this->entityManager->getRepository(AssessmentItem::class)->findBy(['assessmentRevision' => $revision], ['position' => 'ASC']);
        if ([] === $items) {
            throw new QuestionPoolCopyException('Testte soru yok.');
        }

        $map = [];
        $copied = 0;
        $reused = 0;
        $drafts = 0;
        foreach ($items as $item) {
            $question = $item->getQuestion();
            $key = $question->getId()->toRfc4122();
            if (isset($map[$key])) {
                continue;
            }
            if (QuestionScope::Platform === $question->getScope()) {
                $map[$key] = $question->getId();
                continue;
            }
            $twin = $this->questions->poolTwinOf($question);
            if (null === $twin) {
                $copy = $this->questions->copyToPlatform($actor, $question);
                $map[$key] = $copy->getId();
                ++$copied;
                ++$drafts;
                continue;
            }
            $map[$key] = $twin['id'];
            ++$reused;
            if (!$twin['published']) {
                ++$drafts;
            }
        }
        if ($drafts > 0) {
            return ['status' => 'waiting', 'assessment' => null, 'copied' => $copied, 'reused' => $reused, 'drafts' => $drafts];
        }

        $existing = $this->samePlatformTest(array_values(array_map(static fn (Uuid $id): string => $id->toBinary(), $map)));
        if (null !== $existing) {
            return ['status' => 'exists', 'assessment' => $existing, 'copied' => 0, 'reused' => $reused, 'drafts' => 0];
        }

        $sectionSpecs = [];
        foreach ($sections as $section) {
            $itemSpecs = [];
            foreach ($items as $item) {
                if (!$item->getSection()->getId()->equals($section->getId())) {
                    continue;
                }
                $platformQuestion = $this->entityManager->find(Question::class, $map[$item->getQuestion()->getId()->toRfc4122()]);
                if (!$platformQuestion instanceof Question || QuestionStatus::Published !== $platformQuestion->getStatus()) {
                    throw new QuestionPoolCopyException('Havuzdaki soru yayımlanmamış.');
                }
                $platformRevision = $this->questionRevisions->findForQuestionNumber($platformQuestion, $platformQuestion->getCurrentRevisionNumber());
                if (!$platformRevision instanceof QuestionRevision) {
                    throw new QuestionPoolCopyException('Havuzdaki sorunun sürümü bulunamadı.');
                }
                $itemSpecs[] = [
                    'questionId' => $platformQuestion->getId(),
                    'questionRevisionId' => $platformRevision->getId(),
                    'position' => $item->getPosition(),
                    'points' => $item->getPoints(),
                    'penaltyPoints' => $item->getPenaltyPoints(),
                    'required' => $item->isRequired(),
                    'optionOrderMode' => $item->getOptionOrderMode(),
                ];
            }
            $sectionSpecs[] = [
                'title' => $section->getTitle(),
                'instructions' => $section->getInstructions(),
                'position' => $section->getPosition(),
                'durationSeconds' => $section->getDurationSeconds(),
                'questionOrderMode' => $section->getQuestionOrderMode(),
                'items' => $itemSpecs,
            ];
        }

        try {
            $assessment = $this->assessments->createDraftAssessment(
                $actor,
                AssessmentScope::Platform,
                null,
                $source->getType(),
                $source->getGradeLevel(),
                $revision->getTitle(),
                $revision->getDescription(),
                $revision->getInstructions(),
                $revision->getDurationSeconds(),
                $revision->getNavigationMode(),
                $revision->getQuestionOrderMode(),
                $revision->getOptionOrderMode(),
                $revision->getResultReleasePolicy(),
                $revision->getPassScorePercentage(),
                $sectionSpecs,
                'pool_copy',
                $source->getSubject(),
            );
        } catch (AssessmentException $exception) {
            throw new QuestionPoolCopyException('Test kopyalanamadı: '.$exception->getMessage());
        }

        return ['status' => 'created', 'assessment' => $assessment, 'copied' => 0, 'reused' => $reused, 'drafts' => 0];
    }

    /**
     * A non-archived platform test whose current revision uses exactly these questions.
     *
     * @param list<string> $questionIds binary ids
     */
    private function samePlatformTest(array $questionIds): ?Assessment
    {
        sort($questionIds);
        $candidates = $this->connection->fetchFirstColumn(
            "SELECT DISTINCT a.id FROM assessments a
             INNER JOIN assessment_revisions r ON r.assessment_id = a.id AND r.revision_number = a.current_revision_number
             INNER JOIN assessment_items i ON i.assessment_revision_id = r.id
             WHERE a.scope = 'platform' AND a.status <> 'archived' AND i.question_id IN (?)",
            [$questionIds],
            [ArrayParameterType::BINARY],
        );
        foreach ($candidates as $candidate) {
            $ids = $this->connection->fetchFirstColumn(
                'SELECT DISTINCT i.question_id FROM assessment_items i
                 INNER JOIN assessment_revisions r ON r.id = i.assessment_revision_id
                 INNER JOIN assessments a ON a.id = r.assessment_id AND r.revision_number = a.current_revision_number
                 WHERE a.id = ?',
                [$candidate],
                [\Doctrine\DBAL\ParameterType::BINARY],
            );
            $ids = array_map('strval', $ids);
            sort($ids);
            if ($ids === $questionIds) {
                $found = $this->entityManager->find(Assessment::class, Uuid::fromBinary((string) $candidate));

                return $found instanceof Assessment ? $found : null;
            }
        }

        return null;
    }
}
