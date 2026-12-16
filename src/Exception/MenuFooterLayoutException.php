<?php

declare(strict_types=1);

namespace App\Exception;

final class MenuFooterLayoutException extends \RuntimeException
{
    public const REASON_UNAUTHORIZED = 'unauthorized';
    public const REASON_INVALID = 'invalid';
    public const REASON_CONFLICT = 'conflict';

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
            'Menü ve alt bilgi düzenini değiştirme yetkiniz yok.',
        );
    }

    public static function invalid(string $message): self
    {
        return new self(self::REASON_INVALID, $message);
    }

    public static function conflict(): self
    {
        return new self(
            self::REASON_CONFLICT,
            'Menü ve alt bilgi düzeni başka bir oturumda güncellendi. Güncel düzen yeniden yüklendi; lütfen kontrol edip tekrar kaydedin.',
        );
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
