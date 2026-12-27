<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Open setup work for one institution: active classrooms with no active teacher assignment and
 * teacher invitations that are still usable.
 */
final readonly class InstitutionWorkspaceTodo
{
    public function __construct(
        public int $classroomsWithoutTeacher,
        public int $pendingTeacherInvites,
        public int $coursesWithoutTeacher = 0,
        public int $pendingStudentInvites = 0,
    ) {
    }

    public function isEmpty(): bool
    {
        return 0 === $this->classroomsWithoutTeacher && 0 === $this->pendingTeacherInvites
            && 0 === $this->coursesWithoutTeacher && 0 === $this->pendingStudentInvites;
    }
}
