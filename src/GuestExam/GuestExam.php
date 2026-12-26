<?php

declare(strict_types=1);

namespace App\GuestExam;

use App\Entity\Assessment;
use App\Entity\AssessmentAccessPolicy;
use App\Entity\AssessmentItem;
use App\Entity\AssessmentRevision;
use App\Entity\GuestExamRun;
use App\Entity\QuestionAnswerKey;
use App\Enum\AssessmentScope;
use App\Enum\AssessmentStatus;
use App\Enum\QuestionType;
use App\Enum\ResourceAccessClass;
use App\Exception\QuestionException;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\FeatureFlags;
use App\Presentation\ResultPresentation;
use App\Question\Answer\QuestionAnswerIntegrityHasher;
use App\Question\Content\QuestionContentView;
use App\Question\Content\QuestionPlainText;
use App\Repository\QuestionAnswerKeyRepository;
use App\Repository\QuestionRevisionOptionRepository;
use App\Service\StudentAssessmentPractice;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * M02 misafir denemesi: lets a visitor without an account solve a published platform test whose
 * access policy is "free". Free tests are already open to every student, so this does not widen
 * paid access; the feature flag keeps it off until the platform turns it on. Correct answers and
 * explanations are not shown to the guest; they appear on the student's own result page after
 * the run is claimed.
 */
final class GuestExam
{
    public const LIST_LIMIT = 60;
    public const COOKIE = 'testlig_guest_exam';
    /** A guest run can be solved and claimed for this long. */
    public const RUN_TTL = '+30 days';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FeatureFlags $featureFlags,
        private readonly StudentAssessmentPractice $practice,
        private readonly QuestionRevisionOptionRepository $options,
        private readonly QuestionAnswerKeyRepository $answerKeys,
        private readonly QuestionAnswerIntegrityHasher $hasher,
        private readonly ResultPresentation $presentation,
        private readonly ClockInterface $clock,
    ) {
    }

    public function enabled(): bool
    {
        return $this->featureFlags->isEnabled(FeatureFlag::GuestExam);
    }

    /**
     * @return list<array{code: string, title: string, subject: string, grade: int, count: int}>
     */
    public function catalog(): array
    {
        $rows = [];
        foreach ($this->freeAssessments() as $assessment) {
            $revision = $assessment->getPublishedRevision();
            if (!$revision instanceof AssessmentRevision || !$this->practice->revisionEligibleForPracticeDiscovery($revision)) {
                continue;
            }
            $count = \count($this->items($revision));
            if (0 === $count) {
                continue;
            }
            $rows[] = [
                'code' => $assessment->getCode(),
                'title' => $revision->getTitle(),
                'subject' => $this->presentation->subjectName($assessment->getSubject()),
                'grade' => $assessment->getGradeLevel()->value,
                'count' => $count,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => [$a['grade'], $a['subject'], $a['title']] <=> [$b['grade'], $b['subject'], $b['title']]);

        return $rows;
    }

    public function find(string $code): ?Assessment
    {
        if (1 !== preg_match('/^[a-f0-9]{32}$/', $code)) {
            return null;
        }
        foreach ($this->freeAssessments($code) as $assessment) {
            $revision = $assessment->getPublishedRevision();
            if ($revision instanceof AssessmentRevision && $this->practice->revisionEligibleForPracticeDiscovery($revision) && [] !== $this->items($revision)) {
                return $assessment;
            }
        }

        return null;
    }

    /**
     * Starts (or resumes) the visitor's run of this test. Returns the raw token to keep in the cookie.
     *
     * @return array{run: GuestExamRun, token: string}
     */
    public function start(Assessment $assessment, ?string $token): array
    {
        $existing = $this->runFor($token);
        if (null !== $existing && null !== $token && !$existing->isFinished()
            && $existing->getAssessment()->getId()->equals($assessment->getId())) {
            return ['run' => $existing, 'token' => $token];
        }
        $revision = $assessment->getPublishedRevision();
        if (!$revision instanceof AssessmentRevision) {
            throw new GuestExamException('Bu deneme şu anda açık değil.');
        }
        $newToken = bin2hex(random_bytes(24));
        $run = new GuestExamRun(hash('sha256', $newToken), $assessment, $revision, \count($this->items($revision)), $this->clock->now());
        $this->entityManager->persist($run);
        $this->entityManager->flush();

        return ['run' => $run, 'token' => $newToken];
    }

    public function runFor(?string $token): ?GuestExamRun
    {
        if (null === $token || 1 !== preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }
        $run = $this->entityManager->getRepository(GuestExamRun::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);
        if (!$run instanceof GuestExamRun || $run->getStartedAt()->modify(self::RUN_TTL) < $this->clock->now()) {
            return null;
        }

        return $run;
    }

    /**
     * @return array{position: int, count: int, stem: list<string>, stem_blocks: list<array<string, mixed>>, options: list<array{index: int, text: string, blocks: list<array<string, mixed>>, selected: bool}>, answered: list<bool>}
     */
    public function question(GuestExamRun $run, int $position): array
    {
        $items = $this->items($run->getRevision());
        $count = \count($items);
        $position = max(1, min($position, $count));
        $item = $items[$position - 1];
        $revisionId = $item->getQuestionRevision()->getId()->toRfc4122();
        $selected = $run->getAnswers()[$revisionId] ?? null;
        $options = [];
        foreach ($this->optionRows($item) as $index => $option) {
            $options[] = ['index' => $index + 1, 'text' => $option['text'], 'blocks' => $option['blocks'], 'selected' => $option['key'] === $selected];
        }
        $answered = [];
        foreach ($items as $row) {
            $answered[] = isset($run->getAnswers()[$row->getQuestionRevision()->getId()->toRfc4122()]);
        }

        return [
            'position' => $position,
            'count' => $count,
            'stem' => QuestionPlainText::lines($item->getQuestionRevision()->getStemContent()),
            'stem_blocks' => QuestionContentView::blocks($item->getQuestionRevision()->getStemContent(), false),
            'options' => $options,
            'answered' => $answered,
        ];
    }

    public function choose(GuestExamRun $run, int $position, int $choice): void
    {
        if ($run->isFinished()) {
            throw new GuestExamException('Bu denemeyi bitirdin.');
        }
        $items = $this->items($run->getRevision());
        $item = $items[$position - 1] ?? null;
        if (!$item instanceof AssessmentItem) {
            throw new GuestExamException('Soru bulunamadı.');
        }
        $option = $this->optionRows($item)[$choice - 1] ?? null;
        if (null === $option) {
            throw new GuestExamException('Önce bir seçenek işaretle.');
        }
        $run->choose($item->getQuestionRevision()->getId()->toRfc4122(), $option['key']);
        $this->entityManager->flush();
    }

    public function finish(GuestExamRun $run): void
    {
        if ($run->isFinished()) {
            return;
        }
        $correct = 0;
        foreach ($this->items($run->getRevision()) as $item) {
            $revision = $item->getQuestionRevision();
            $chosen = $run->getAnswers()[$revision->getId()->toRfc4122()] ?? null;
            if (null !== $chosen && $chosen === $this->correctKey($item)) {
                ++$correct;
            }
        }
        $run->finish($correct, $this->clock->now());
        $this->entityManager->flush();
    }

    /**
     * @return array{title: string, subject: string, grade: int, count: int, correct: int, wrong: int, blank: int, percent: int}
     */
    public function result(GuestExamRun $run): array
    {
        $answered = 0;
        foreach ($this->items($run->getRevision()) as $item) {
            if (isset($run->getAnswers()[$item->getQuestionRevision()->getId()->toRfc4122()])) {
                ++$answered;
            }
        }
        $count = $run->getItemCount();
        $correct = (int) $run->getCorrectCount();

        return [
            'title' => $run->getRevision()->getTitle(),
            'subject' => $this->presentation->subjectName($run->getAssessment()->getSubject()),
            'grade' => $run->getAssessment()->getGradeLevel()->value,
            'count' => $count,
            'correct' => $correct,
            'wrong' => max(0, $answered - $correct),
            'blank' => max(0, $count - $answered),
            'percent' => $count > 0 ? (int) round($correct * 100 / $count) : 0,
        ];
    }

    /**
     * Single-choice items in delivery order (sections, then items). Guest runs are not shuffled.
     *
     * @return list<AssessmentItem>
     */
    public function items(AssessmentRevision $revision): array
    {
        /** @var list<AssessmentItem> $items */
        $items = $this->entityManager->createQueryBuilder()
            ->select('i', 's', 'qr')
            ->from(AssessmentItem::class, 'i')
            ->join('i.section', 's')
            ->join('i.questionRevision', 'qr')
            ->andWhere('i.assessmentRevision = :revision')
            ->setParameter('revision', $revision->getId(), 'uuid')
            ->orderBy('s.position', 'ASC')
            ->addOrderBy('i.position', 'ASC')
            ->getQuery()
            ->getResult();

        return array_values(array_filter($items, static fn (AssessmentItem $item): bool => QuestionType::SingleChoice === $item->getQuestionRevision()->getType()));
    }

    /**
     * @return list<Assessment>
     */
    private function freeAssessments(?string $code = null): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(Assessment::class, 'a')
            ->join(AssessmentAccessPolicy::class, 'p', 'WITH', 'p.assessment = a')
            ->andWhere('a.scope = :scope')
            ->andWhere('a.status = :status')
            ->andWhere('p.accessClass = :free')
            ->setParameter('scope', AssessmentScope::Platform)
            ->setParameter('status', AssessmentStatus::Published)
            ->setParameter('free', ResourceAccessClass::Free)
            ->setMaxResults(self::LIST_LIMIT);
        if (null !== $code) {
            $qb->andWhere('a.code = :code')->setParameter('code', $code);
        }
        /** @var list<Assessment> $rows */
        $rows = $qb->getQuery()->getResult();

        return $rows;
    }

    /**
     * @return list<array{key: string, text: string, blocks: list<array<string, mixed>>}>
     */
    private function optionRows(AssessmentItem $item): array
    {
        $byKey = [];
        foreach ($this->options->findByRevision($item->getQuestionRevision()) as $option) {
            $byKey[$option->getStableKey()] = $option;
        }
        $rows = [];
        foreach ($this->options->listStableKeysForRevisionOrdered($item->getQuestionRevision()->getId()) as $key) {
            if (!isset($byKey[$key])) {
                continue;
            }
            $content = $byKey[$key]->getContent();
            $rows[] = ['key' => $key, 'text' => implode(' ', QuestionPlainText::lines($content)), 'blocks' => QuestionContentView::blocks($content, false)];
        }

        return $rows;
    }

    private function correctKey(AssessmentItem $item): ?string
    {
        $revision = $item->getQuestionRevision();
        $key = $this->answerKeys->findOneByRevision($revision);
        if (!$key instanceof QuestionAnswerKey) {
            return null;
        }
        try {
            $this->hasher->verify($key->getAnswerIntegrityHmac(), $key->getAnswerPayload(), $key->getAnswerType(), $revision->getId());
        } catch (QuestionException) {
            return null;
        }
        $stable = $key->getAnswerPayload()['correctStableKey'] ?? null;

        return \is_string($stable) ? $stable : null;
    }
}
