<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Report\ParentWeeklyReport;
use App\Service\ParentLinkQuery;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Görev 90: linked parent sees one child's weekly study counts.
 */
final class ParentWeeklyReportController extends AbstractController
{
    public function __construct(
        private readonly ParentLinkQuery $parents,
        private readonly ParentWeeklyReport $report,
    ) {
    }

    #[Route('/veli/cocuk/{reference}/haftalik', name: 'app_parent_child_weekly', methods: ['GET'], requirements: ['reference' => '[a-f0-9]{20}'])]
    #[IsGranted('ROLE_PARENT')]
    public function weekly(Request $request, string $reference): Response
    {
        $parent = $this->getUser();
        if (!$parent instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $student = $this->parents->studentForParent($parent, $reference);
        if (!$student instanceof User) {
            throw $this->createNotFoundException();
        }

        $week = $request->query->get('hafta');

        return $this->render('parent/child_weekly.html.twig', [
            'child_name' => trim($student->getFirstName().' '.$student->getLastName()),
            'child_reference' => $reference,
            'report' => $this->report->forStudent($student->getId(), \is_string($week) ? $week : null),
        ]);
    }
}
