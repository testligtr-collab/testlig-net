<?php

declare(strict_types=1);

namespace App\Exception;

final class FeedbackException extends \RuntimeException
{
    public const REASON_UNAUTHORIZED = 'unauthorized';
    public const REASON_NOT_FOUND = 'not_found';
    public const REASON_INVALID_TYPE = 'invalid_type';
    public const REASON_INVALID_SUBJECT = 'invalid_subject';
    public const REASON_INVALID_BODY = 'invalid_body';
    public const REASON_INVALID_FORM = 'invalid_form';
    public const REASON_CONFLICT = 'conflict';
    public const REASON_RATE_LIMITED = 'rate_limited';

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
        return new self('Geri bildirim bulunamadı.', self::REASON_NOT_FOUND);
    }

    public static function invalidType(): self
    {
        return new self('Geri bildirim türünü seçin.', self::REASON_INVALID_TYPE);
    }

    public static function invalidSubject(string $message): self
    {
        return new self($message, self::REASON_INVALID_SUBJECT);
    }

    public static function invalidBody(string $message): self
    {
        return new self($message, self::REASON_INVALID_BODY);
    }

    public static function invalidForm(): self
    {
        return new self('Form bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.', self::REASON_INVALID_FORM);
    }

    public static function conflict(): self
    {
        return new self('Geri bildirim siz sayfayı açtıktan sonra güncellendi. Sayfa güncel durumla yenilendi; lütfen kontrol edip tekrar deneyin.', self::REASON_CONFLICT);
    }

    public static function rateLimited(): self
    {
        return new self('Çok sık istek gönderildi. Lütfen biraz sonra tekrar deneyin.', self::REASON_RATE_LIMITED);
    }
}
