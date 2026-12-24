<?php

declare(strict_types=1);

namespace App\Service\ManagedStudent;

use App\Entity\Classroom;

final readonly class StudentImportPlan
{
    /**
     * @param list<array{classroom: Classroom, input: ManagedStudentInput, grade: string, section: string}> $valid
     * @param list<ManagedStudentRowError>                                                                  $errors
     */
    public function __construct(
        public array $valid,
        public array $errors,
    ) {
    }

    /**
     * @return array<string, array{classroom: Classroom, inputs: list<ManagedStudentInput>}>
     */
    public function byClassroom(): array
    {
        $groups = [];
        foreach ($this->valid as $item) {
            $id = $item['classroom']->getId()->toRfc4122();
            $groups[$id] ??= ['classroom' => $item['classroom'], 'inputs' => []];
            $groups[$id]['inputs'][] = $item['input'];
        }

        return $groups;
    }
}
