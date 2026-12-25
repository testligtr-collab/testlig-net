<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * M26 destek yazışması: messages after the first answer (owner follow-ups and further support
 * answers). The opening message stays in support_tickets.body, the first answer in reply_body.
 */
#[ORM\Entity]
#[ORM\Table(name: 'support_ticket_messages')]
#[ORM\Index(name: 'idx_support_ticket_messages_ticket', columns: ['ticket_id', 'created_at'])]
class SupportTicketMessage
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'ticket_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private SupportTicket $ticket;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'author_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $author;

    #[ORM\Column(name: 'from_staff')]
    private bool $fromStaff;

    #[ORM\Column(type: Types::TEXT, length: 65535)]
    private string $body;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(SupportTicket $ticket, User $author, bool $fromStaff, string $body, \DateTimeImmutable $now)
    {
        $this->id = new UuidV7();
        $this->ticket = $ticket;
        $this->author = $author;
        $this->fromStaff = $fromStaff;
        $this->body = $body;
        $this->createdAt = UtcInstant::ensure($now);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getTicket(): SupportTicket
    {
        return $this->ticket;
    }

    public function isFromStaff(): bool
    {
        return $this->fromStaff;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
