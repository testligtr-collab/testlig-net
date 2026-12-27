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
    public const REASON_INVALID_ASSIGNMENT = 'invalid_assignment';
    public const REASON_ALREADY_ASSIGNED = 'already_assigned';
    public const REASON_ASSIGNMENT_NOT_FOUND = 'assignment_not_found';
    public const REASON_ASSIGNMENT_NOT_ACTIVE = 'assignment_not_active';
    public const REASON_RATE_LIMITED = 'rate_limited';
    public const REASON_CONFLICT = 'conflict';
    public const REASON_QUESTION_HIDDEN = 'question_hidden';
    public const REASON_INVALID_MODERATION_REASON = 'invalid_moderation_reason';
    public const REASON_PUBLICATION_NOT_FOUND = 'publication_not_found';
    public const REASON_PUBLICATION_ALREADY_EXISTS = 'publication_already_exists';
    public const REASON_INVALID_PUBLICATION_INPUT = 'invalid_publication_input';
    public const REASON_INVALID_PUBLICATION_TRANSITION = 'invalid_publication_transition';
    public const REASON_SOURCE_NOT_ELIGIBLE = 'source_not_eligible';
    public const REASON_PUBLICATION_CONFLICT = 'publication_conflict';
    public const REASON_INVALID_REPORT = 'invalid_report';
    public const REASON_ALREADY_REPORTED = 'already_reported';
    public const REASON_REPORT_NOT_FOUND = 'report_not_found';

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

    public static function invalidAssignment(string $message): self
    {
        return new self($message, self::REASON_INVALID_ASSIGNMENT);
    }

    public static function alreadyAssigned(): self
    {
        return new self('Bu uzman seçilen platform dersine zaten atanmış.', self::REASON_ALREADY_ASSIGNED);
    }

    public static function assignmentNotFound(): self
    {
        return new self('Uzman ders atama kaydı bulunamadı.', self::REASON_ASSIGNMENT_NOT_FOUND);
    }

    public static function assignmentNotActive(): self
    {
        return new self('Bu uzman ders ataması zaten kaldırılmış.', self::REASON_ASSIGNMENT_NOT_ACTIVE);
    }

    public static function rateLimited(): self
    {
        return new self('Çok sık istek gönderildi. Lütfen biraz sonra tekrar deneyin.', self::REASON_RATE_LIMITED);
    }

    public static function dailyQuestionLimitReached(): self
    {
        return new self('Bugünkü soru hakkın doldu. Yarın yeniden soru sorabilirsin.', self::REASON_RATE_LIMITED);
    }

    public static function invalidReport(string $message): self
    {
        return new self($message, self::REASON_INVALID_REPORT);
    }

    public static function alreadyReported(): self
    {
        return new self('Bu içeriği zaten bildirdin. Teşekkürler!', self::REASON_ALREADY_REPORTED);
    }

    public static function reportNotFound(): self
    {
        return new self('Bildirim kaydı bulunamadı.', self::REASON_REPORT_NOT_FOUND);
    }

    public static function conflict(): self
    {
        return new self('Kayıt eşzamanlı olarak güncellendi. Lütfen tekrar deneyin.', self::REASON_CONFLICT);
    }

    public static function moderationConflict(): self
    {
        return new self('Soru moderasyon durumu siz formu açtıktan sonra güncellendi. Sayfa güncel durumla yenilendi; lütfen kontrol edip tekrar deneyin.', self::REASON_CONFLICT);
    }

    public static function questionHidden(): self
    {
        return new self('Bu soru moderasyon nedeniyle erişime kapalıdır; yanıt kaydedilemez.', self::REASON_QUESTION_HIDDEN);
    }

    public static function invalidModerationReason(string $message): self
    {
        return new self($message, self::REASON_INVALID_MODERATION_REASON);
    }

    public static function publicationNotFound(): self
    {
        return new self('Vitrin yayın kaydı bulunamadı.', self::REASON_PUBLICATION_NOT_FOUND);
    }

    public static function publicationAlreadyExists(): self
    {
        return new self('Bu kaynak soru için zaten bir vitrin yayın kaydı mevcut.', self::REASON_PUBLICATION_ALREADY_EXISTS);
    }

    public static function invalidPublicationInput(string $message): self
    {
        return new self($message, self::REASON_INVALID_PUBLICATION_INPUT);
    }

    public static function invalidPublicationTransition(): self
    {
        return new self('Yayın kaydı bu durumdan istenen duruma geçirilemez.', self::REASON_INVALID_PUBLICATION_TRANSITION);
    }

    public static function sourceNotEligible(string $message = 'Yalnız görünür, yanıtlanmış ve platform kapsamındaki sorular vitrine alınabilir.'): self
    {
        return new self($message, self::REASON_SOURCE_NOT_ELIGIBLE);
    }

    public static function publicationConflict(): self
    {
        return new self('Vitrin yayın kaydı siz formu açtıktan sonra güncellendi. Sayfa güncel durumla yenilendi; lütfen kontrol edip tekrar deneyin.', self::REASON_PUBLICATION_CONFLICT);
    }
}
