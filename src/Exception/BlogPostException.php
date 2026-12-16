<?php

declare(strict_types=1);

namespace App\Exception;

use App\Enum\BlogFailureReason;

final class BlogPostException extends \RuntimeException
{
    public function __construct(
        private readonly BlogFailureReason $reason,
        string $message,
    ) {
        parent::__construct($message);
    }

    public function getReason(): BlogFailureReason
    {
        return $this->reason;
    }

    public static function invalidInput(string $message = 'Başlık, özet veya metin geçersiz. HTML kullanılamaz.'): self
    {
        return new self(BlogFailureReason::InvalidInput, $message);
    }

    public static function categoryRequired(): self
    {
        return new self(BlogFailureReason::CategoryRequired, 'Yayımlamak için bir blog kategorisi seçin.');
    }

    public static function invalidTransition(): self
    {
        return new self(BlogFailureReason::InvalidTransition, 'Bu yayın durumu geçişi yapılamaz.');
    }

    public static function separationOfDuties(): self
    {
        return new self(BlogFailureReason::SeparationOfDuties, 'Blog yazısını oluşturan veya son düzenleyen yetkili kendi yazısını yayımlayamaz.');
    }

    public static function unauthorized(): self
    {
        return new self(BlogFailureReason::Unauthorized, 'Bu işlem için yetkiniz yok.');
    }

    public static function notFound(): self
    {
        return new self(BlogFailureReason::NotFound, 'Blog kaydı veya kategorisi bulunamadı.');
    }

    public static function conflict(): self
    {
        return new self(BlogFailureReason::Conflict, 'Kayıt bu sırada güncellendi veya eşzamanlı işlemle çakıştı. Sayfayı yenileyip tekrar deneyin.');
    }

    public static function duplicateSubmission(): self
    {
        return new self(BlogFailureReason::Conflict, 'Bu form zaten gönderildi; yinelenen taslak oluşturulmadı.');
    }
}
