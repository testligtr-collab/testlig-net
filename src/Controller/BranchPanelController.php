<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\InstitutionBranchManagers;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * M05 şube paneli: read-only pages for a branch manager. Every page re-checks the active link;
 * any other branch or classroom is a plain 404.
 */
#[Route('/sube-paneli')]
#[IsGranted('ROLE_USER')]
final class BranchPanelController extends AbstractController
{
    public function __construct(private readonly InstitutionBranchManagers $managers)
    {
    }

    #[Route('', name: 'app_branch_panel', methods: ['GET'])]
    public function index(): Response
    {
        $branches = $this->managers->branchesFor($this->account());
        if ([] === $branches) {
            throw new NotFoundHttpException('Not Found');
        }
        if (1 === \count($branches)) {
            return $this->redirectToRoute('app_branch_panel_branch', ['branch' => $branches[0]->getId()->toRfc4122()]);
        }

        return $this->noStore($this->render('branch_panel/index.html.twig', ['branches' => $branches]));
    }

    #[Route('/{branch}', name: 'app_branch_panel_branch', methods: ['GET'], requirements: ['branch' => '[0-9a-f-]{36}'])]
    public function branch(string $branch): Response
    {
        $row = $this->managers->managedBranch($this->account(), $branch);
        if (null === $row) {
            throw new NotFoundHttpException('Not Found');
        }

        return $this->noStore($this->render('branch_panel/branch.html.twig', [
            'branch' => $row,
            'classrooms' => $this->managers->classroomsOf($row),
        ]));
    }

    #[Route('/{branch}/sinif/{classroom}', name: 'app_branch_panel_classroom', methods: ['GET'], requirements: ['branch' => '[0-9a-f-]{36}', 'classroom' => '[0-9a-f-]{36}'])]
    public function classroom(string $branch, string $classroom): Response
    {
        $row = $this->managers->managedBranch($this->account(), $branch);
        $class = null === $row ? null : $this->managers->classroomIn($row, $classroom);
        if (null === $row || null === $class) {
            throw new NotFoundHttpException('Not Found');
        }

        return $this->noStore($this->render('branch_panel/classroom.html.twig', [
            'branch' => $row,
            'classroom' => $class,
            'students' => $this->managers->rosterOf($class),
        ]));
    }

    private function account(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
