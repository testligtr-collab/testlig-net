<?php

declare(strict_types=1);

namespace App\Parent;

use App\Entity\User;
use App\Enum\NotificationType;
use App\Repository\UserRepository;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\InvitationCodeDigestHasher;
use App\Service\Notification\NotificationPublisher;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Parent follow-up (Hüseyin, 30.12.2026): once a WEEK ("bunaltmayalım"), tell each parent what new
 * platform tests, videos and documents were published for their child's grade. One grouped
 * notification per parent and child per ISO week; it runs inside the existing Monday
 * app:parent:weekly-email job, so no new server schedule is needed. The parent turns it off on
 * /bildirimler/ayarlar (site and e-mail separately) or with "Tüm bildirimleri durdur".
 */
final class ChildNewContentNotifier
{
    /** Learning content types that count as "video" or "doküman" for parents. */
    private const VIDEO_TYPES = ['video'];
    private const DOCUMENT_TYPES = ['document', 'worksheet'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly NotificationPublisher $publisher,
        private readonly UserRepository $users,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly InvitationCodeDigestHasher $hasher,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array{grades: int, parents: int, sent: int, skipped: int}
     */
    public function run(\DateTimeImmutable $since, bool $dryRun = false): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $counts = $this->newContentByGrade($since, $now);
        $stats = ['grades' => \count($counts), 'parents' => 0, 'sent' => 0, 'skipped' => 0];
        if ([] === $counts) {
            return $stats;
        }
        $week = $now->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('o-\\WW');
        foreach ($this->verifiedLinks(array_keys($counts)) as $link) {
            ++$stats['parents'];
            $parent = $this->users->find(Uuid::fromBinary($link['parent_user_id']));
            if (!$parent instanceof User || $parent->isDemo() || !$this->activeUsers->isActiveAndVerified($parent)) {
                ++$stats['skipped'];
                continue;
            }
            $grade = (int) $link['grade_level'];
            $linkId = Uuid::fromBinary($link['id']);
            $child = trim((string) $link['first_name']);
            $summary = $this->summary($counts[$grade]);
            if ($dryRun) {
                ++$stats['sent'];
                continue;
            }
            $notification = $this->publisher->deliver(
                $parent,
                NotificationType::ChildNewContent,
                ('' !== $child ? $child : 'Çocuğun').' için yeni içerik',
                'Geçen hafta '.$grade.'. sınıfta yeni yayınlananlar: '.$summary.'.',
                'parent_link',
                $linkId,
                'app_parent_child',
                ['reference' => $this->hasher->parentPanelReference($linkId)],
                'child-new-content:'.$linkId->toRfc4122().':'.$week,
            );
            null === $notification ? ++$stats['skipped'] : ++$stats['sent'];
        }

        return $stats;
    }

    /**
     * @param array{tests: int, videos: int, documents: int} $c
     */
    public function summary(array $c): string
    {
        $parts = [];
        if ($c['tests'] > 0) {
            $parts[] = $c['tests'].' test';
        }
        if ($c['videos'] > 0) {
            $parts[] = $c['videos'].' video';
        }
        if ($c['documents'] > 0) {
            $parts[] = $c['documents'].' doküman';
        }

        return implode(', ', $parts);
    }

    /**
     * @return array<int, array{tests: int, videos: int, documents: int}>
     */
    private function newContentByGrade(\DateTimeImmutable $since, \DateTimeImmutable $until): array
    {
        $conn = $this->entityManager->getConnection();
        $from = $since->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $to = $until->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $out = [];
        $blank = ['tests' => 0, 'videos' => 0, 'documents' => 0];
        foreach ($conn->fetchAllAssociative(
            "SELECT grade_level, COUNT(*) AS n FROM assessments
             WHERE scope = 'platform' AND status = 'published' AND published_at >= ? AND published_at <= ?
             GROUP BY grade_level",
            [$from, $to],
        ) as $row) {
            $grade = (int) $row['grade_level'];
            $out[$grade] ??= $blank;
            $out[$grade]['tests'] += (int) $row['n'];
        }
        foreach ($conn->fetchAllAssociative(
            "SELECT grade_level, content_type, COUNT(*) AS n FROM learning_contents
             WHERE scope = 'platform' AND status = 'published' AND published_at >= ? AND published_at <= ?
               AND content_type IN ('video', 'document', 'worksheet')
             GROUP BY grade_level, content_type",
            [$from, $to],
        ) as $row) {
            $grade = (int) $row['grade_level'];
            $out[$grade] ??= $blank;
            $type = (string) $row['content_type'];
            if (\in_array($type, self::VIDEO_TYPES, true)) {
                $out[$grade]['videos'] += (int) $row['n'];
            } elseif (\in_array($type, self::DOCUMENT_TYPES, true)) {
                $out[$grade]['documents'] += (int) $row['n'];
            }
        }

        return $out;
    }

    /**
     * @param list<int> $grades
     *
     * @return list<array<string, mixed>>
     */
    private function verifiedLinks(array $grades): array
    {
        $placeholders = implode(', ', array_fill(0, \count($grades), '?'));

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT l.id, l.parent_user_id, sp.grade_level, u.first_name
             FROM parent_student_links l
             INNER JOIN student_profiles sp ON sp.user_id = l.student_user_id
             INNER JOIN users u ON u.id = l.student_user_id
             WHERE l.status = 'verified' AND l.ended_at IS NULL AND sp.grade_level IN ($placeholders)
             ORDER BY l.verified_at",
            $grades,
            array_fill(0, \count($grades), ParameterType::INTEGER),
        );

        return $rows;
    }
}
