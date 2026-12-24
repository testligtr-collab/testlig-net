<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Dto\AdminCurriculumThemeOutcomeView;
use App\Entity\CurriculumProgram;
use App\Repository\CurriculumLearningOutcomeRepository;
use App\Repository\CurriculumOutcomeThemeLinkRepository;

final class CurriculumProgramAdminView
{
    public const AUTOMATIC_SOURCE_LABEL = 'Kaynak: TYMM-2026 (otomatik)';

    public function __construct(
        private readonly CurriculumOutcomeThemeLinkRepository $links,
        private readonly CurriculumLearningOutcomeRepository $outcomes,
    ) {
    }

    /**
     * @return array<string, list<AdminCurriculumThemeOutcomeView>>
     */
    public function themeOutcomesByUnit(CurriculumProgram $program): array
    {
        $byUnit = [];
        foreach ($this->links->findForProgramOrdered($program) as $link) {
            $unitId = $link->getUnit()->getId()->toRfc4122();
            $homeTheme = $link->getOutcome()->getUnit()->getPosition();
            $also = $homeTheme !== $link->getUnit()->getPosition()
                ? 'ayrıca: Tema '.$homeTheme
                : null;
            $byUnit[$unitId][] = new AdminCurriculumThemeOutcomeView(
                $link->getOfficialCode(),
                $link->getOutcome()->getDescription(),
                $link->getOutcome()->getStatus()->value,
                $also,
                $link->getComponents(),
            );
        }

        return $byUnit;
    }

    public function isAutomaticTymm(CurriculumProgram $program): bool
    {
        return $this->links->countForProgram($program) > 0;
    }

    /**
     * @param list<CurriculumProgram> $programs
     *
     * @return array<string, array{outcomeCount: int, automaticTymm: bool}>
     */
    public function listMeta(array $programs): array
    {
        $outcomeCounts = $this->outcomes->countByPrograms($programs);
        $linkCounts = $this->links->countByPrograms($programs);
        $meta = [];
        foreach ($programs as $program) {
            $id = $program->getId()->toRfc4122();
            $meta[$id] = [
                'outcomeCount' => $outcomeCounts[$id] ?? 0,
                'automaticTymm' => ($linkCounts[$id] ?? 0) > 0,
            ];
        }

        return $meta;
    }
}
