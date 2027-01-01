<?php

declare(strict_types=1);

namespace App\Report\National;

use App\Http\LenientInt;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * Filters of the Türkiye-wide report. Every id is optional; an id that is not a UUID is ignored.
 */
final class NationalReportFilter
{
    public function __construct(
        public readonly ?Uuid $provinceId = null,
        public readonly ?Uuid $districtId = null,
        public readonly ?Uuid $schoolId = null,
        public readonly ?int $grade = null,
        public readonly ?Uuid $subjectId = null,
        public readonly ?Uuid $unitId = null,
        public readonly ?Uuid $outcomeId = null,
        public readonly ?Uuid $assessmentId = null,
        public readonly ?\DateTimeImmutable $from = null,
        public readonly ?\DateTimeImmutable $to = null,
    ) {
    }

    /**
     * @param bool $allowSchools false for roles that may only see province and district level
     */
    public static function fromRequest(Request $request, bool $allowSchools = true): self
    {
        $q = $request->query;
        $grade = LenientInt::get($q, 'sinif', 0);

        return new self(
            self::uuid($q->getString('il')),
            self::uuid($q->getString('ilce')),
            $allowSchools ? self::uuid($q->getString('okul')) : null,
            $grade >= 1 && $grade <= 12 ? $grade : null,
            self::uuid($q->getString('ders')),
            self::uuid($q->getString('unite')),
            self::uuid($q->getString('kazanim')),
            self::uuid($q->getString('test')),
            self::date($q->getString('baslangic'), false),
            self::date($q->getString('bitis'), true),
        );
    }

    /**
     * The same filter without any location: used for the Türkiye average.
     */
    public function withoutLocation(): self
    {
        return new self(null, null, null, $this->grade, $this->subjectId, $this->unitId, $this->outcomeId, $this->assessmentId, $this->from, $this->to);
    }

    public function hasLocation(): bool
    {
        return null !== $this->provinceId || null !== $this->districtId || null !== $this->schoolId;
    }

    /**
     * @return array<string, string>
     */
    public function toQuery(): array
    {
        $out = [];
        foreach ([
            'il' => $this->provinceId, 'ilce' => $this->districtId, 'okul' => $this->schoolId,
            'ders' => $this->subjectId, 'unite' => $this->unitId, 'kazanim' => $this->outcomeId, 'test' => $this->assessmentId,
        ] as $key => $id) {
            if (null !== $id) {
                $out[$key] = $id->toRfc4122();
            }
        }
        if (null !== $this->grade) {
            $out['sinif'] = (string) $this->grade;
        }
        if (null !== $this->from) {
            $out['baslangic'] = $this->from->format('Y-m-d');
        }
        if (null !== $this->to) {
            $out['bitis'] = $this->to->format('Y-m-d');
        }

        return $out;
    }

    private static function uuid(string $value): ?Uuid
    {
        $value = trim($value);

        return '' !== $value && Uuid::isValid($value) ? Uuid::fromString($value) : null;
    }

    private static function date(string $value, bool $endOfDay): ?\DateTimeImmutable
    {
        $value = trim($value);
        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('Europe/Istanbul'));
        if (false === $date) {
            return null;
        }
        if ($endOfDay) {
            $date = $date->setTime(23, 59, 59);
        }

        return $date->setTimezone(new \DateTimeZone('UTC'));
    }
}
