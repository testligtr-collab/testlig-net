<?php

declare(strict_types=1);

namespace App\Report\National;

use Symfony\Component\Uid\Uuid;

/**
 * Narrows the report to one institution's own results (its attempts and the students of the
 * given classrooms). Kurum and öğretmen reports always pass a scope; they never see other
 * institutions' rows, whatever the filter says.
 */
final class NationalReportScope
{
    /**
     * @param list<Uuid> $classroomIds empty means every classroom of the institution
     */
    public function __construct(
        public readonly Uuid $institutionId,
        public readonly array $classroomIds = [],
        public readonly ?Uuid $studentUserId = null,
    ) {
    }
}
