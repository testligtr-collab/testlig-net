<?php

declare(strict_types=1);

namespace App\Exception;

final class SupportTicketException extends \RuntimeException
{
    public const REASON_UNAUTHORIZED = 'unauthorized';
    public const REASON_NOT_FOUND = 'not_found';
    public const REASON_INVALID_SUBJECT = 'invalid_subject';
    public const REASON_INVALID_BODY = 'invalid_body';
    public const REASON_INVALID_REPLY = 'invalid_reply';
    public const REASON_INVALID_FORM = 'invalid_form';
    public const REASON_ALREADY_REPLIED = 'already_replied';
    public const REASON_CONFLICT = 'conflict';
    public const REASON_RATE_LIMITED = 'rate_limited';
    public const REASON_CLOSED = 'closed';
    public const REASON_NOT_ANSWERED = 'not_answered';
    public const REASON_INVALID_NAME = 'invalid_name';
    public const REASON_INVALID_EMAIL = 'invalid_email';
    public const REASON_SPAM = 'spam';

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
        return new self('Destek talebi bulunamadı.', self::REASON_NOT_FOUND);
    }

    public static function invalidSubject(string $message): self
    {
        return new self($message, self::REASON_INVALID_SUBJECT);
    }

    public static function invalidBody(string $message): self
    {
        return new self($message, self::REASON_INVALID_BODY);
    }

    public static function invalidReply(string $message): self
    {
        return new self($message, self::REASON_INVALID_REPLY);
    }

    public static function invalidForm(): self
    {
        return new self('Form bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.', self::REASON_INVALID_FORM);
    }

    public static function alreadyReplied(): self
    {
        return new self('Bu destek talebi yanıtlandı. Talep sahibi yeniden yazarsa tekrar yanıtlayabilirsin.', self::REASON_ALREADY_REPLIED);
    }

    public static function conflict(): self
    {
        return new self('Destek talebi siz formu açtıktan sonra güncellendi. Sayfa güncel durumla yenilendi; lütfen kontrol edip tekrar deneyin.', self::REASON_CONFLICT);
    }

    public static function closed(): self
    {
        return new self('Bu destek talebi kapandı; yeni bir mesaj eklenemez. Gerekirse yeni bir talep aç.', self::REASON_CLOSED);
    }

    public static function notAnsweredYet(): self
    {
        return new self('Talebin henüz yanıtlanmadı. Destek ekibinin yanıtından sonra yeniden yazabilirsin.', self::REASON_NOT_ANSWERED);
    }

    public static function rateLimited(): self
    {
        return new self('Çok sık istek gönderildi. Lütfen biraz sonra tekrar deneyin.', self::REASON_RATE_LIMITED);
    }

    public static function invalidName(string $message): self
    {
        return new self($message, self::REASON_INVALID_NAME);
    }

    public static function invalidEmail(string $message): self
    {
        return new self($message, self::REASON_INVALID_EMAIL);
    }

    public static function spam(): self
    {
        return new self('Spam işaretli talep üzerinde bu işlem yapılamaz. Önce spam işaretini kaldırın.', self::REASON_SPAM);
    }
}
