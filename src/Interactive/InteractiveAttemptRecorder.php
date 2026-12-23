<?php

declare(strict_types=1);

namespace App\Interactive;

use App\Entity\InteractiveAttempt;
use App\Entity\LearningContent;
use App\Entity\LearningContentRevision;
use App\Entity\User;
use App\Enum\LearningContentStatus;
use App\Enum\LearningContentType;
use App\Enum\UserRole;
use App\Repository\InteractiveAttemptRepository;
use App\Service\ActiveVerifiedUserPolicy;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final class InteractiveAttemptRecorder
{
    public const MAX_COUNT = 200;
    public const MAX_DURATION = 7200;
    public const MAX_SCORE = 100000;

    public function __construct(
        private readonly InteractiveAttemptRepository $attempts,
        private readonly ActiveVerifiedUserPolicy $actors,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.interactive_result_session')]
        private readonly RateLimiterFactory $limiter,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function record(User $user, LearningContent $content, array $payload, string $sessionKey): InteractiveAttempt
    {
        if (!$this->actors->isActiveAndVerified($user) || !\in_array(UserRole::Student->value, $user->getRoles(), true)) {
            throw new InteractiveAttemptException('Sonuç kaydı için öğrenci girişi gerekir.', 403);
        }
        if (LearningContentStatus::Published !== $content->getStatus() || !$this->interactive($content)) {
            throw new InteractiveAttemptException('Etkinlik bulunamadı.', 404);
        }
        $revision = $content->getPublishedRevision();
        if (!$revision instanceof LearningContentRevision || !$revision->isSealed()) {
            throw new InteractiveAttemptException('Etkinlik bulunamadı.', 404);
        }
        if (!$this->limiter->create($sessionKey)->consume(1)->isAccepted()) {
            throw new InteractiveAttemptException('Çok fazla sonuç gönderildi. Biraz sonra yeniden dene.', 429);
        }

        $score = $this->intField($payload, 'score', 0, self::MAX_SCORE);
        $correct = $this->intField($payload, 'correct', 0, self::MAX_COUNT, 0);
        $wrong = $this->intField($payload, 'wrong', 0, self::MAX_COUNT, 0);
        $duration = $this->intField($payload, 'durationSec', 0, self::MAX_DURATION, 0);
        $bestStreak = null;
        if (\array_key_exists('bestStreak', $payload) && null !== $payload['bestStreak']) {
            $bestStreak = $this->intField($payload, 'bestStreak', 0, self::MAX_COUNT);
        }

        $attempt = InteractiveAttempt::record(
            $user,
            $content,
            $revision,
            $score,
            $correct,
            $wrong,
            $bestStreak,
            $duration,
            \DateTimeImmutable::createFromInterface($this->clock->now()),
        );
        $this->attempts->save($attempt);

        return $attempt;
    }

    private function interactive(LearningContent $content): bool
    {
        return LearningContentType::EducationalGame === $content->getContentType()
            || LearningContentType::Simulation === $content->getContentType();
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function intField(array $payload, string $key, int $min, int $max, ?int $default = null): int
    {
        if (!\array_key_exists($key, $payload) && null !== $default) {
            return $default;
        }
        $value = $payload[$key] ?? null;
        if (\is_string($value) && 1 === preg_match('/^-?\d+$/', $value)) {
            $value = (int) $value;
        }
        if (!\is_int($value) || $value < $min || $value > $max) {
            throw new InteractiveAttemptException('Sonuç değerleri geçersiz.', 422);
        }

        return $value;
    }
}
