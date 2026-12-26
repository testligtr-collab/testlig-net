<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\User;
use App\Entity\UserNotification;
use App\Enum\NotificationType;
use App\Repository\UserNotificationRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final class NotificationPublisher
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserNotificationRepository $notifications,
        private readonly ClockInterface $clock,
        private readonly NotificationPreferences $preferences,
    ) {
    }

    /**
     * Fan-out entry point: publishes unless the recipient turned both channels of this type off.
     *
     * @param array<string, scalar>|null $targetParams
     */
    public function deliver(
        User $recipient,
        NotificationType $type,
        string $title,
        string $body,
        string $sourceType,
        Uuid $sourceId,
        ?string $targetRoute,
        ?array $targetParams,
        string $idempotencyKey,
    ): ?UserNotification {
        if ($this->preferences->skipsDelivery($recipient, $type)) {
            return null;
        }

        return $this->publish($recipient, $type, $title, $body, $sourceType, $sourceId, $targetRoute, $targetParams, $idempotencyKey);
    }

    /**
     * @param array<string, scalar>|null $targetParams
     */
    public function publish(
        User $recipient,
        NotificationType $type,
        string $title,
        string $body,
        string $sourceType,
        Uuid $sourceId,
        ?string $targetRoute,
        ?array $targetParams,
        string $idempotencyKey,
    ): UserNotification {
        $title = $this->plainText($title, UserNotification::TITLE_MAX, 'title');
        $body = $this->plainText($body, UserNotification::BODY_MAX, 'body');
        $sourceType = $this->token($sourceType, UserNotification::SOURCE_TYPE_MAX, 'source type');
        $idempotencyKey = trim($idempotencyKey);
        if ('' === $idempotencyKey || mb_strlen($idempotencyKey, 'UTF-8') > UserNotification::IDEMPOTENCY_KEY_MAX) {
            throw new \InvalidArgumentException('Invalid notification idempotency key.');
        }
        if (null !== $targetRoute) {
            $targetRoute = $this->token($targetRoute, UserNotification::TARGET_ROUTE_MAX, 'target route');
        }
        $targetParams = $this->routeParams($targetParams);

        $existing = $this->notifications->findByIdempotencyKey($idempotencyKey);
        if ($existing instanceof UserNotification) {
            return $existing;
        }

        $notification = UserNotification::create(
            $recipient,
            $type,
            $title,
            $body,
            $sourceType,
            $sourceId,
            $targetRoute,
            $targetParams,
            $idempotencyKey,
            UtcInstant::ensure($this->clock->now()),
        );
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->persist($notification);
            $this->entityManager->flush();
            $connection->commit();

            return $notification;
        } catch (UniqueConstraintViolationException $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->entityManager->detach($notification);
            $existing = $this->notifications->findByIdempotencyKey($idempotencyKey);
            if ($existing instanceof UserNotification) {
                return $existing;
            }

            throw $exception;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->entityManager->detach($notification);

            throw $exception;
        }
    }

    private function plainText(string $value, int $maxLength, string $field): string
    {
        $value = strip_tags($value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);
        if ('' === $value) {
            throw new \InvalidArgumentException(\sprintf('Notification %s cannot be empty.', $field));
        }

        return mb_substr($value, 0, $maxLength, 'UTF-8');
    }

    private function token(string $value, int $maxLength, string $field): string
    {
        $value = trim($value);
        if ('' === $value
            || mb_strlen($value, 'UTF-8') > $maxLength
            || 1 !== preg_match('/^[a-z][a-z0-9_.-]*$/', $value)
        ) {
            throw new \InvalidArgumentException(\sprintf('Invalid notification %s.', $field));
        }

        return $value;
    }

    /**
     * @param array<mixed>|null $params
     *
     * @return array<string, bool|float|int|string>|null
     */
    private function routeParams(?array $params): ?array
    {
        if (null === $params) {
            return null;
        }
        $clean = [];
        foreach ($params as $key => $value) {
            if (!\is_string($key) || '' === $key || !\is_scalar($value)) {
                throw new \InvalidArgumentException('Notification target params must contain scalar named route parameters.');
            }
            $clean[$key] = $value;
        }

        return $clean;
    }
}
