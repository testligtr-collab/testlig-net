<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Failure while creating or resetting an institution-managed student account (Görev 82).
 * Messages are safe to show to the institution leader.
 */
final class ManagedStudentException extends \RuntimeException
{
    public const NOT_FOUND = 'not_found';
    public const UNAUTHORIZED = 'unauthorized';
    public const UNAVAILABLE = 'unavailable';
    public const INVALID = 'invalid';
    public const DUPLICATE_SCHOOL_NUMBER = 'duplicate_school_number';
    public const CAPACITY = 'capacity';
    public const NOTICE_REQUIRED = 'notice_required';
    public const NOT_MANAGED = 'not_managed';
    public const CONFLICT = 'conflict';

    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self(self::NOT_FOUND, 'Sınıf ya da öğrenci bulunamadı.');
    }

    public static function unauthorized(): self
    {
        return new self(self::UNAUTHORIZED, 'Bu işlem için yetkin yok.');
    }

    public static function unavailable(): self
    {
        return new self(self::UNAVAILABLE, 'Bu sınıf şu an öğrenci kabul etmiyor (sınıf, eğitim yılı ya da kurum etkin değil).');
    }

    public static function invalid(string $message): self
    {
        return new self(self::INVALID, $message);
    }

    public static function duplicateSchoolNumber(string $number): self
    {
        return new self(self::DUPLICATE_SCHOOL_NUMBER, \sprintf('%s numaralı öğrenci kurumda zaten kayıtlı.', $number));
    }

    public static function capacity(): self
    {
        return new self(self::CAPACITY, 'Sınıf kontenjanı dolu.');
    }

    public static function noticeRequired(): self
    {
        return new self(self::NOTICE_REQUIRED, 'Devam etmek için veli aydınlatma metnini verdiğini onayla.');
    }

    public static function notManaged(): self
    {
        return new self(self::NOT_MANAGED, 'Bu öğrenci kendi e-postasıyla kayıtlı; şifresini kendisi yeniler.');
    }

    public static function conflict(): self
    {
        return new self(self::CONFLICT, 'Aynı anda başka bir işlem yapıldı. Lütfen tekrar dene.');
    }
}
