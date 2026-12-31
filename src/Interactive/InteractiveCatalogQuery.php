<?php

declare(strict_types=1);

namespace App\Interactive;

use App\Entity\LearningContent;
use App\Enum\GradeLevel;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentStatus;
use App\Enum\LearningContentType;
use App\LearningContent\Content\LearningContentDocument;
use App\Repository\LearningContentRepository;
use App\Repository\SubjectRepository;

/**
 * Published platform games and simulations for the student and guest catalogs.
 */
final class InteractiveCatalogQuery
{
    public function __construct(
        private readonly LearningContentRepository $contents,
        private readonly SubjectRepository $subjects,
    ) {
    }

    /**
     * @return list<array{title: string, subject: string, grade: int, label: string, href: string}>
     */
    public function list(LearningContentType $type, ?GradeLevel $grade, ?string $subjectCode, bool $guestOnly): array
    {
        $qb = $this->contents->createQueryBuilder('content')
            ->addSelect('subject', 'revision')
            ->innerJoin('content.subject', 'subject')
            ->innerJoin('content.publishedRevision', 'revision')
            ->andWhere('content.scope = :scope')
            ->andWhere('content.status = :status')
            ->andWhere('content.contentType = :type')
            ->setParameter('scope', LearningContentScope::Platform)
            ->setParameter('status', LearningContentStatus::Published)
            ->setParameter('type', $type)
            ->orderBy('content.title', 'ASC')
            ->addOrderBy('content.id', 'ASC');
        if ($grade instanceof GradeLevel) {
            $qb->andWhere('content.gradeLevel = :grade')->setParameter('grade', $grade);
        }
        if (\is_string($subjectCode) && '' !== $subjectCode) {
            $qb->andWhere('subject.code = :subject')->setParameter('subject', $subjectCode);
        }

        /** @var list<LearningContent> $rows */
        $rows = $qb->getQuery()->getResult();
        $cards = [];
        foreach ($rows as $content) {
            $revision = $content->getPublishedRevision();
            if (null === $revision) {
                continue;
            }
            try {
                $document = LearningContentDocument::fromArray($revision->getStructuredContent());
            } catch (\InvalidArgumentException) {
                continue;
            }
            if (!$document->isInteractive()) {
                continue;
            }
            if ($guestOnly && !$this->guestAllowed($content->getContentType(), $document)) {
                continue;
            }
            $cards[] = [
                'title' => $content->getTitle(),
                'subject' => $content->getSubject()->getName(),
                'grade' => $content->getGradeLevel()->value,
                'label' => $this->label($document),
                'href' => '/etkinlik/'.$content->getId()->toRfc4122(),
            ];
        }

        return $cards;
    }

    /**
     * Filter choices that lead somewhere (Hüseyin: lise kapalıyken 9–12 ve boş dersler görünmesin):
     * grades and subjects that have at least one published platform card of this type.
     *
     * @param callable(GradeLevel): bool $gradeAllowed
     *
     * @return array{grades: list<int>, subjects: list<array{code: string, name: string}>}
     */
    public function filterOptions(LearningContentType $type, ?GradeLevel $grade, callable $gradeAllowed): array
    {
        $grades = [];
        $subjects = [];
        $rows = $this->contents->createQueryBuilder('content')
            ->select('content.gradeLevel AS grade', 'subject.code AS code', 'subject.name AS name')
            ->innerJoin('content.subject', 'subject')
            ->innerJoin('content.publishedRevision', 'revision')
            ->andWhere('content.scope = :scope')
            ->andWhere('content.status = :status')
            ->andWhere('content.contentType = :type')
            ->setParameter('scope', LearningContentScope::Platform)
            ->setParameter('status', LearningContentStatus::Published)
            ->setParameter('type', $type)
            ->groupBy('content.gradeLevel', 'subject.code', 'subject.name')
            ->getQuery()
            ->getArrayResult();
        foreach ($rows as $row) {
            $level = $row['grade'] instanceof GradeLevel ? $row['grade'] : GradeLevel::tryFrom((int) $row['grade']);
            if (!$level instanceof GradeLevel || !$gradeAllowed($level)) {
                continue;
            }
            $grades[$level->value] = true;
            if (null === $grade || $grade === $level) {
                $subjects[(string) $row['code']] = (string) $row['name'];
            }
        }
        $grades = array_keys($grades);
        sort($grades);
        asort($subjects);
        $subjectRows = [];
        foreach ($subjects as $code => $name) {
            $subjectRows[] = ['code' => (string) $code, 'name' => $name];
        }

        return ['grades' => $grades, 'subjects' => $subjectRows];
    }

    /**
     * Grades that have at least one published card, so an empty grade can point to the full ones.
     *
     * @return list<int>
     */
    public function gradesWithContent(LearningContentType $type, bool $guestOnly = false): array
    {
        $grades = [];
        foreach ($this->list($type, null, null, $guestOnly) as $card) {
            $grades[$card['grade']] = true;
        }
        $grades = array_keys($grades);
        sort($grades);

        return $grades;
    }

    /**
     * @return list<array{code: string, name: string}>
     */
    public function subjects(): array
    {
        $rows = [];
        foreach ($this->subjects->findActiveOrdered() as $subject) {
            $rows[] = [
                'code' => $subject->getCode(),
                'name' => $subject->getName(),
            ];
        }

        return $rows;
    }

    public function guestAllowed(LearningContentType $type, LearningContentDocument $document): bool
    {
        if (!$document->isInteractive()) {
            return false;
        }
        if (LearningContentType::EducationalGame === $type) {
            return true === ($document->interactivePayload['guest'] ?? false);
        }

        return LearningContentType::Simulation === $type;
    }

    public function label(LearningContentDocument $document): string
    {
        $engine = $document->engine ?? '';
        if (str_starts_with($engine, 'sim:')) {
            return null === $document->interactivePayload ? 'Simülasyon' : 'Simülasyon görevi';
        }

        return match ($engine) {
            'game:balon' => 'Balon patlatma',
            'game:hiz-yarisi' => 'Hız yarışı',
            'game:eslestirme' => 'Eşleştirme',
            'game:dogru-yanlis' => 'Doğru yanlış',
            'game:bosluk' => 'Boşluk doldurma',
            'game:siralama' => 'Sıralama',
            'game:kategori' => 'Kategori',
            'game:kelime' => 'Kelime',
            'game:kelime-tahmin' => 'Kelime tahmini',
            'game:saat' => 'Saat',
            'game:alisveris' => 'Alışveriş',
            'game:hedef-sayi' => 'Hedef sayı',
            'game:xox' => 'XOX',
            default => 'Oyun',
        };
    }
}
