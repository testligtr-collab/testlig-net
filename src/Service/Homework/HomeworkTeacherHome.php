<?php

declare(strict_types=1);

namespace App\Service\Homework;

use App\Dto\HomeworkTeacherHomeView;
use App\Entity\User;
use App\Service\ActiveVerifiedUserPolicy;
use App\Time\UtcInstant;
use Psr\Clock\ClockInterface;

/**
 * Teacher block of /calisma-alani. Null when the actor has no open-scope classroom, so the block
 * is never shown with empty placeholder numbers. Four queries, independent of row counts.
 */
final class HomeworkTeacherHome
{
    public const PENDING_LIMIT = 8;

    public function __construct(
        private readonly HomeworkTeacherScope $scope,
        private readonly HomeworkTeacherSubmissionQuery $submissions,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly ClockInterface $clock,
    ) {
    }

    public function forActor(User $actor): ?HomeworkTeacherHomeView
    {
        if (!$this->activeUsers->isActiveAndVerified($actor)) {
            return null;
        }
        $classrooms = $this->scope->classroomSummaries($actor, UtcInstant::ensure($this->clock->now()));
        if ([] === $classrooms) {
            return null;
        }
        $pending = $this->submissions->pendingEvaluations($actor, self::PENDING_LIMIT);
        $institutions = [];
        $activeHomework = 0;
        foreach ($classrooms as $classroom) {
            $institutions[$classroom->institutionName] = true;
            $activeHomework += $classroom->activeHomeworkCount;
        }

        return new HomeworkTeacherHomeView(
            classrooms: $classrooms,
            withInstitution: \count($institutions) > 1,
            studentCount: $this->scope->studentHeadcount($actor),
            activeHomeworkCount: $activeHomework,
            pendingCount: $pending->total,
            pending: $pending->rows,
        );
    }
}
