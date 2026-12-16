<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * One open classroom on the teacher home: active student headcount and the teacher's own
 * not-yet-due assigned homework in that classroom.
 */
final readonly class HomeworkTeacherClassroomSummary
{
    public function __construct(
        public string $name,
        public string $institutionName,
        public int $studentCount,
        public int $activeHomeworkCount,
    ) {
    }

    public function label(bool $withInstitution): string
    {
        return $withInstitution ? $this->name.' — '.$this->institutionName : $this->name;
    }
}
