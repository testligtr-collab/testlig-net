<?php

declare(strict_types=1);

namespace App\Exception;

use App\Enum\SitePageFailureReason;

final class SitePageException extends \RuntimeException
{
    public function __construct(
        private readonly SitePageFailureReason $reason,
        string $message,
    ) {
        parent::__construct($message);
    }

    public function getReason(): SitePageFailureReason
    {
        return $this->reason;
    }

    public static function invalidInput(string $message = 'Başlık, adres, özet veya metin geçersiz. HTML kullanılamaz.'): self
    {
        return new self(SitePageFailureReason::InvalidInput, $message);
    }

    public static function invalidTransition(string $message = 'Bu yayın durumu geçişi yapılamaz.'): self
    {
        return new self(SitePageFailureReason::InvalidTransition, $message);
    }

    public static function unauthorized(): self
    {
        return new self(SitePageFailureReason::Unauthorized, 'Bu işlem için yetkiniz yok.');
    }

    public static function notFound(): self
    {
        return new self(SitePageFailureReason::NotFound, 'Sayfa bulunamadı.');
    }

    public static function conflict(): self
    {
        return new self(SitePageFailureReason::Conflict, 'Kayıt bu sırada güncellendi veya eşzamanlı işlemle çakıştı. Sayfayı yenileyip tekrar deneyin.');
    }

    public static function duplicateSubmission(): self
    {
        return new self(SitePageFailureReason::Conflict, 'Bu form zaten gönderildi; yinelenen taslak oluşturulmadı.');
    }
}
