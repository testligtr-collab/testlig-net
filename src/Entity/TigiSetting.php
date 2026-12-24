<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\TigiSettingRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Single-row Tigi settings: visibility and the shared fallback texts.
 */
#[ORM\Entity(repositoryClass: TigiSettingRepository::class)]
#[ORM\Table(name: 'tigi_settings')]
#[ORM\UniqueConstraint(name: 'uniq_tigi_settings_key', columns: ['settings_key'])]
#[ORM\Index(name: 'idx_tigi_settings_updated_by', columns: ['updated_by_id'])]
class TigiSetting
{
    public const DEFAULT_KEY = 'tigi';
    public const TEXT_MAX = 500;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(name: 'settings_key', length: 32)]
    private string $settingsKey = self::DEFAULT_KEY;

    #[ORM\Column]
    private bool $enabled;

    #[ORM\Column(name: 'greeting_text', length: self::TEXT_MAX)]
    private string $greetingText;

    #[ORM\Column(name: 'unknown_text', length: self::TEXT_MAX)]
    private string $unknownText;

    #[ORM\Column(name: 'off_topic_text', length: self::TEXT_MAX)]
    private string $offTopicText;

    #[ORM\Column(name: 'personal_warning_text', length: self::TEXT_MAX)]
    private string $personalWarningText;

    #[ORM\Column(name: 'whatsapp_number', length: 20, options: ['default' => ''])]
    private string $whatsappNumber = '';

    #[ORM\Column(name: 'whatsapp_button_enabled', options: ['default' => false])]
    private bool $whatsappButtonEnabled = false;

    #[ORM\Column(name: 'whatsapp_tigi_enabled', options: ['default' => false])]
    private bool $whatsappTigiEnabled = false;

    #[ORM\Column(name: 'allow_user_hide', options: ['default' => true])]
    private bool $allowUserHide = true;

    #[ORM\Column(name: 'mobile_hidden_default', options: ['default' => false])]
    private bool $mobileHiddenDefault = false;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'updated_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $updatedBy;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    private function __construct(
        bool $enabled,
        string $greetingText,
        string $unknownText,
        string $offTopicText,
        string $personalWarningText,
        ?User $actor,
        \DateTimeImmutable $now,
    ) {
        $this->id = new UuidV7();
        $this->enabled = $enabled;
        $this->greetingText = $greetingText;
        $this->unknownText = $unknownText;
        $this->offTopicText = $offTopicText;
        $this->personalWarningText = $personalWarningText;
        $this->updatedBy = $actor;
        $now = UtcInstant::ensure($now);
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    public static function create(
        bool $enabled,
        string $greetingText,
        string $unknownText,
        string $offTopicText,
        string $personalWarningText,
        ?User $actor,
        \DateTimeImmutable $now,
    ): self {
        return new self(
            $enabled,
            self::requireText($greetingText),
            self::requireText($unknownText),
            self::requireText($offTopicText),
            self::requireText($personalWarningText),
            $actor,
            $now,
        );
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getGreetingText(): string
    {
        return $this->greetingText;
    }

    public function getUnknownText(): string
    {
        return $this->unknownText;
    }

    public function getOffTopicText(): string
    {
        return $this->offTopicText;
    }

    public function getPersonalWarningText(): string
    {
        return $this->personalWarningText;
    }

    public function getWhatsappNumber(): string
    {
        return $this->whatsappNumber;
    }

    public function isWhatsappButtonEnabled(): bool
    {
        return $this->whatsappButtonEnabled;
    }

    public function isWhatsappTigiEnabled(): bool
    {
        return $this->whatsappTigiEnabled;
    }

    public function allowsUserHide(): bool
    {
        return $this->allowUserHide;
    }

    public function isMobileHiddenDefault(): bool
    {
        return $this->mobileHiddenDefault;
    }

    public function revise(
        bool $enabled,
        string $greetingText,
        string $unknownText,
        string $offTopicText,
        string $personalWarningText,
        User $actor,
        \DateTimeImmutable $now,
        bool $allowUserHide = true,
        bool $mobileHiddenDefault = false,
    ): void {
        $this->enabled = $enabled;
        $this->greetingText = self::requireText($greetingText);
        $this->unknownText = self::requireText($unknownText);
        $this->offTopicText = self::requireText($offTopicText);
        $this->personalWarningText = self::requireText($personalWarningText);
        $this->allowUserHide = $allowUserHide;
        $this->mobileHiddenDefault = $mobileHiddenDefault;
        $this->updatedBy = $actor;
        $this->updatedAt = UtcInstant::ensure($now);
    }

    public function reviseWhatsapp(
        string $whatsappNumber,
        bool $whatsappButtonEnabled,
        User $actor,
        \DateTimeImmutable $now,
    ): void {
        $whatsappNumber = trim($whatsappNumber);
        if ('' !== $whatsappNumber && 1 !== preg_match('/^[0-9]{10,15}$/', $whatsappNumber)) {
            throw new \InvalidArgumentException('WhatsApp numarası geçersiz.');
        }
        if ($whatsappButtonEnabled && '' === $whatsappNumber) {
            throw new \InvalidArgumentException('WhatsApp düğmesi için iş numarası gerekli.');
        }
        $this->whatsappNumber = $whatsappNumber;
        $this->whatsappButtonEnabled = $whatsappButtonEnabled;
        $this->whatsappTigiEnabled = false;
        $this->updatedBy = $actor;
        $this->updatedAt = UtcInstant::ensure($now);
    }

    public function getUpdatedBy(): ?User
    {
        return $this->updatedBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private static function requireText(string $text): string
    {
        $text = trim($text);
        if ('' === $text || mb_strlen($text) > self::TEXT_MAX) {
            throw new \InvalidArgumentException('Tigi setting text is invalid.');
        }

        return $text;
    }
}
