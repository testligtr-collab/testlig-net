<?php

declare(strict_types=1);

namespace App\Exception;

final class QnaException extends \RuntimeException
{
    public const REASON_UNAUTHORIZED = 'unauthorized';
    public const REASON_NOT_FOUND = 'not_found';
    public const REASON_TOPIC_NOT_ACCESSIBLE = 'topic_not_accessible';
    public const REASON_INVALID_QUESTION = 'invalid_question';
    public const REASON_INVALID_ANSWER = 'invalid_answer';
    public const REASON_ALREADY_ANSWERED = 'already_answered';
    public const REASON_RATE_LIMITED = 'rate_limited';
    public const REASON_CONFLICT = 'conflict';

    private function __construct(
        string $message,
        private readonly string $reason,
    ) {
        parent::__construct($message);
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public static function unauthorized(): self
    {
        return new self('Bu işlem için yetkiniz yok.', self::REASON_UNAUTHORIZED);
    }

    public static function notFound(): self
    {
        return new self('Soru kaydı bulunamadı.', self::REASON_NOT_FOUND);
    }

    public static function topicNotAccessible(): self
    {
        return new self('Seçilen konu bu hesap için soru sormaya açık değil.', self::REASON_TOPIC_NOT_ACCESSIBLE);
    }

    public static function invalidQuestionText(string $message): self
    {
        return new self($message, self::REASON_INVALID_QUESTION);
    }

    public static function invalidAnswerText(string $message): self
    {
        return new self($message, self::REASON_INVALID_ANSWER);
    }

    public static function alreadyAnswered(): self
    {
        return new self('Bu soru daha önce yanıtlandı; ikinci yanıt eklenemez.', self::REASON_ALREADY_ANSWERED);
    }

    public static function rateLimited(): self
    {
        return new self('Çok sık istek gönderildi. Lütfen biraz sonra tekrar deneyin.', self::REASON_RATE_LIMITED);
    }

    public static function conflict(): self
    {
        return new self('Kayıt eşzamanlı olarak güncellendi. Lütfen tekrar deneyin.', self::REASON_CONFLICT);
    }
}
