<?php

declare(strict_types=1);

namespace App\GuestExam;

use App\Entity\AssessmentDelivery;
use App\Entity\AssessmentItem;
use App\Entity\ExamAccessCode;
use App\Entity\GuestExamRun;
use App\Entity\User;
use App\Enum\AssessmentDeliveryAudienceType;
use App\Enum\AssessmentDeliveryStatus;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * M02 kodla sınav: a teacher gives pupils a short code for one active class assignment; a pupil
 * without an account types the code and their name and solves that test as a guest. Only
 * single-choice tests qualify (they are scored on the spot). The teacher sees the guest results
 * by name on the assignment's results page. Callers check that the teacher may see the assignment.
 */
final class ExamCodeEntry
{
    public const COOKIE = 'testlig_code_exam';
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly GuestExam $guestExam,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.exam_code_entry')]
        private readonly RateLimiterFactory $limiter,
        private readonly \App\Service\SecurityAuditRecorder $audit,
    ) {
    }

    private function record(User $actor, AssessmentDelivery $delivery, \App\Enum\SecurityAuditAction $action): void
    {
        $this->audit->record(new \App\Dto\SecurityAuditContext(
            action: $action,
            actorType: \App\Enum\SecurityAuditActorType::User,
            outcome: \App\Enum\SecurityAuditOutcome::Success,
            actorUser: $actor,
            subjectUser: null,
            metadata: [
                'source' => 'exam_access_code',
                'reason_code' => 'exam_access_code',
                'institution_id' => $delivery->getInstitution()->getId()->toRfc4122(),
                'delivery_id' => $delivery->getId()->toRfc4122(),
            ],
            captureRequestHashes: false,
        ), false);
    }

    public static function normalize(string $code): string
    {
        $clean = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));

        return 6 === \strlen($clean) ? substr($clean, 0, 3).'-'.substr($clean, 3) : $clean;
    }

    /**
     * A code works only for an active class assignment whose test is all single-choice.
     */
    public function supports(AssessmentDelivery $delivery): bool
    {
        if (AssessmentDeliveryAudienceType::Classroom !== $delivery->getAudienceType()) {
            return false;
        }
        $revision = $delivery->getAssessmentPublication()->getAssessmentRevision();
        $all = (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(i.id)')
            ->from(AssessmentItem::class, 'i')
            ->where('i.assessmentRevision = :revision')
            ->setParameter('revision', $revision->getId(), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();

        return $all > 0 && \count($this->guestExam->items($revision)) === $all;
    }

    public function activeFor(AssessmentDelivery $delivery): ?ExamAccessCode
    {
        $row = $this->entityManager->getRepository(ExamAccessCode::class)->findOneBy(
            ['delivery' => $delivery, 'revokedAt' => null],
            ['createdAt' => 'DESC'],
        );

        return $row instanceof ExamAccessCode ? $row : null;
    }

    /**
     * Issues a new code (the old one stops working).
     */
    public function issue(User $teacher, AssessmentDelivery $delivery): ExamAccessCode
    {
        if (!$this->supports($delivery)) {
            throw new GuestExamException('Kodla giriş yalnız tümü çoktan seçmeli sınıf testlerinde kullanılabilir.');
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $this->revokeCodes($delivery);
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            $code = '';
            for ($i = 0; $i < 6; ++$i) {
                $code .= self::ALPHABET[random_int(0, \strlen(self::ALPHABET) - 1)];
            }
            $code = self::normalize($code);
            if (null === $this->entityManager->getRepository(ExamAccessCode::class)->findOneBy(['code' => $code])) {
                $row = new ExamAccessCode($delivery, $code, $teacher, $now);
                $this->entityManager->persist($row);
                $this->record($teacher, $delivery, \App\Enum\SecurityAuditAction::ExamAccessCodeIssued);
                $this->entityManager->flush();

                return $row;
            }
        }
        throw new GuestExamException('Kod oluşturulamadı. Yeniden deneyin.');
    }

    public function revoke(User $teacher, AssessmentDelivery $delivery): void
    {
        if ($this->revokeCodes($delivery) > 0) {
            $this->record($teacher, $delivery, \App\Enum\SecurityAuditAction::ExamAccessCodeRevoked);
        }
        $this->entityManager->flush();
    }

    private function revokeCodes(AssessmentDelivery $delivery): int
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $count = 0;
        foreach ($this->entityManager->getRepository(ExamAccessCode::class)->findBy(['delivery' => $delivery, 'revokedAt' => null]) as $row) {
            $row->revoke($now);
            ++$count;
        }

        return $count;
    }

    /**
     * Starts a guest run for a typed code and name. Returns the raw token for the cookie.
     *
     * @return array{run: GuestExamRun, token: string}
     *
     * @throws GuestExamException with a message for the pupil
     */
    public function start(string $rawCode, string $name, string $clientKey): array
    {
        if (!$this->limiter->create($clientKey)->consume()->isAccepted()) {
            throw new GuestExamException('Çok fazla deneme yaptın. Birkaç dakika sonra yeniden dene.');
        }
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 60 || 1 !== preg_match('/^[\p{L}][\p{L} .\'-]*$/u', $name)) {
            throw new GuestExamException('Adını ve soyadını harflerle yaz (en fazla 60 karakter).');
        }
        $code = $this->entityManager->getRepository(ExamAccessCode::class)->findOneBy(['code' => self::normalize($rawCode)]);
        if (!$code instanceof ExamAccessCode || $code->isRevoked() || !$this->isOpen($code->getDelivery()) || !$this->supports($code->getDelivery())) {
            throw new GuestExamException('Bu kodla açık bir sınav bulunamadı. Kodu öğretmeninden kontrol et.');
        }
        $delivery = $code->getDelivery();
        $revision = $delivery->getAssessmentPublication()->getAssessmentRevision();
        $token = bin2hex(random_bytes(24));
        $run = new GuestExamRun(
            hash('sha256', $token),
            $delivery->getAssessment(),
            $revision,
            \count($this->guestExam->items($revision)),
            $this->clock->now(),
            $code,
            $name,
        );
        $this->entityManager->persist($run);
        $this->entityManager->flush();

        return ['run' => $run, 'token' => $token];
    }

    /**
     * The pupil's run from the cookie, while its code and assignment still accept answers.
     */
    public function runFor(?string $token): ?GuestExamRun
    {
        $run = $this->guestExam->runFor($token);

        return null !== $run && null !== $run->getAccessCode() ? $run : null;
    }

    public function isOpen(AssessmentDelivery $delivery): bool
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        return AssessmentDeliveryStatus::Active === $delivery->getStatus()
            && $delivery->getOpensAt() <= $now
            && $delivery->getClosesAt() > $now;
    }

    /**
     * Finished guest results of an assignment, for its teacher.
     *
     * @return list<array{name: string, correct: int, count: int, percent: int, finished_at: \DateTimeImmutable}>
     */
    public function resultsFor(AssessmentDelivery $delivery): array
    {
        /** @var list<GuestExamRun> $runs */
        $runs = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(GuestExamRun::class, 'r')
            ->innerJoin('r.accessCode', 'c')
            ->where('c.delivery = :delivery')
            ->andWhere('r.finishedAt IS NOT NULL')
            ->setParameter('delivery', $delivery->getId(), 'uuid')
            ->orderBy('r.displayName', 'ASC')
            ->setMaxResults(300)
            ->getQuery()
            ->getResult();
        $rows = [];
        foreach ($runs as $run) {
            $finished = $run->getFinishedAt();
            if (null === $finished) {
                continue;
            }
            $count = $run->getItemCount();
            $correct = (int) $run->getCorrectCount();
            $rows[] = [
                'name' => (string) $run->getDisplayName(),
                'correct' => $correct,
                'count' => $count,
                'percent' => $count > 0 ? (int) round($correct * 100 / $count) : 0,
                'finished_at' => $finished,
            ];
        }

        return $rows;
    }
}
