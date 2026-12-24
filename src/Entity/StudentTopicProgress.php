<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * M08: which catalog topics a student opened and which they marked as finished.
 * Slugs and names are kept so "kaldığın yerden devam et" links without extra lookups;
 * the topic page itself still checks that the topic is published for the student.
 *
 * @internal prefer StudentTopicProgressTracker
 */
#[ORM\Entity]
#[ORM\Table(name: 'student_topic_progress')]
#[ORM\Index(name: 'idx_stp_user_seen', columns: ['user_id', 'last_seen_at'])]
class StudentTopicProgress
{
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Id]
    #[ORM\Column(name: 'topic_id', length: 36)]
    private string $topicId;

    #[ORM\Column(name: 'subject_slug', length: 120)]
    private string $subjectSlug;

    #[ORM\Column(name: 'unit_slug', length: 160)]
    private string $unitSlug;

    #[ORM\Column(name: 'topic_slug', length: 160)]
    private string $topicSlug;

    #[ORM\Column(name: 'topic_name', length: 200)]
    private string $topicName;

    #[ORM\Column(name: 'subject_name', length: 120)]
    private string $subjectName;

    #[ORM\Column(name: 'first_seen_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $firstSeenAt;

    #[ORM\Column(name: 'last_seen_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $lastSeenAt;

    #[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $completedAt = null;

    public function __construct(User $user, string $topicId, string $subjectSlug, string $unitSlug, string $topicSlug, string $subjectName, string $topicName, \DateTimeImmutable $now)
    {
        $this->user = $user;
        $this->topicId = $topicId;
        $this->firstSeenAt = UtcInstant::ensure($now);
        $this->touch($subjectSlug, $unitSlug, $topicSlug, $subjectName, $topicName, $now);
    }

    public function touch(string $subjectSlug, string $unitSlug, string $topicSlug, string $subjectName, string $topicName, \DateTimeImmutable $now): void
    {
        $this->subjectSlug = mb_substr($subjectSlug, 0, 120);
        $this->unitSlug = mb_substr($unitSlug, 0, 160);
        $this->topicSlug = mb_substr($topicSlug, 0, 160);
        $this->subjectName = mb_substr($subjectName, 0, 120);
        $this->topicName = mb_substr($topicName, 0, 200);
        $this->lastSeenAt = UtcInstant::ensure($now);
    }

    public function setCompleted(bool $completed, \DateTimeImmutable $now): void
    {
        $this->completedAt = $completed ? ($this->completedAt ?? UtcInstant::ensure($now)) : null;
    }

    public function getTopicId(): string
    {
        return $this->topicId;
    }

    public function getSubjectSlug(): string
    {
        return $this->subjectSlug;
    }

    public function getUnitSlug(): string
    {
        return $this->unitSlug;
    }

    public function getTopicSlug(): string
    {
        return $this->topicSlug;
    }

    public function getTopicName(): string
    {
        return $this->topicName;
    }

    public function getSubjectName(): string
    {
        return $this->subjectName;
    }

    public function getLastSeenAt(): \DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function getCompletedAt(): ?\DateTimeImmutable
    {
        return $this->completedAt;
    }
}
