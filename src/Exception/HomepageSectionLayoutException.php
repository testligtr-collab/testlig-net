<?php

declare(strict_types=1);

namespace App\Exception;

final class HomepageSectionLayoutException extends \RuntimeException
{
    public const REASON_UNAUTHORIZED = 'unauthorized';
    public const REASON_CONFLICT = 'conflict';
    public const REASON_INVALID = 'invalid';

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
            'Ana sayfa bölümlerini yalnızca aktif ve e-postası doğrulanmış Süper Yönetici yönetebilir.',
        );
    }

    public static function conflict(): self
    {
        return new self(
            self::REASON_CONFLICT,
            'Ana sayfa bölüm düzeni siz formu açtıktan sonra başka bir işlemle güncellendi. Eski form kaydedilmedi; güncel düzen yüklendi.',
        );
    }

    public static function invalid(string $message): self
    {
        return new self(self::REASON_INVALID, $message);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
