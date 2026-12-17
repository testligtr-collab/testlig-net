<?php

declare(strict_types=1);

namespace App\Exception;

final class PlatformSettingsException extends \RuntimeException
{
    public const REASON_UNAUTHORIZED = 'unauthorized';
    public const REASON_CONFLICT = 'conflict';
    public const REASON_INVALID = 'invalid';
    public const REASON_RATE_LIMITED = 'rate_limited';

    private function __construct(
        private readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function unauthorized(): self
    {
        return new self(
            self::REASON_UNAUTHORIZED,
            'Platform ayarlarını yalnızca aktif ve e-postası doğrulanmış Süper Yönetici yönetebilir.',
        );
    }

    public static function conflict(): self
    {
        return new self(
            self::REASON_CONFLICT,
            'Platform ayarları siz formu açtıktan sonra başka bir işlemle güncellendi. Eski form kaydedilmedi; güncel değerler yüklendi.',
        );
    }

    public static function invalid(string $message): self
    {
        return new self(self::REASON_INVALID, $message);
    }

    public static function rateLimited(?string $message = null): self
    {
        return new self(
            self::REASON_RATE_LIMITED,
            $message ?? 'Bağlantı testi dakikada en fazla 3 kez yapılabilir. Biraz sonra tekrar deneyin.',
        );
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
