<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Exception\ParentStudentLinkException;
use App\Http\LenientInt;
use App\Service\ParentLinkQuery;
use App\Service\ParentStudentLinkCodeManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/veli')]
#[IsGranted('ROLE_PARENT')]
final class ParentDashboardController extends AbstractController
{
    public function __construct(
        private readonly ParentStudentLinkCodeManager $links,
        private readonly ParentLinkQuery $query,
        private readonly \App\Learning\StudentWeeklyActivity $weekly,
        private readonly \App\Learning\StudentDailyPlan $dailyPlan,
        private readonly \App\Report\StudentMasteryQuery $mastery,
        private readonly \App\Parent\ChildActivitySummary $activity,
        private readonly \App\Service\StudentProfileManager $profiles,
    ) {
    }

    #[Route('', name: 'app_parent_dashboard', methods: ['GET'])]
    public function dashboard(Request $request): Response
    {
        $parent = $this->parent();
        $children = $this->query->childrenForParent($parent);
        if ([] === $children) {
            return $this->redirectToRoute('app_parent_link');
        }

        $selected = $children[0];
        if ($request->query->has('cocuk')) {
            $reference = $request->query->getString('cocuk');
            $selected = null;
            foreach ($children as $child) {
                if (hash_equals($child->reference, $reference)) {
                    $selected = $child;
                    break;
                }
            }
            if (null === $selected) {
                throw $this->createNotFoundException();
            }
        }

        $scored = 0;
        $scoreSum = 0.0;
        foreach ($selected->recentTests as $summary) {
            if (!$summary->showScores || null === $summary->percentage) {
                continue;
            }
            $raw = rtrim($summary->percentage, '%');
            if (is_numeric($raw)) {
                $scoreSum += (float) $raw;
                ++$scored;
            }
        }

        $student = $this->query->studentForParent($parent, $selected->reference);

        return $this->render('parent/dashboard.html.twig', [
            'parent_name' => $parent->getFirstName(),
            'children' => $children,
            'selected' => $selected,
            'selected_average' => $scored > 0 ? (int) round($scoreSum / $scored) : null,
            'week' => null !== $student ? $this->weekly->forStudent($student) : null,
            'plan' => null !== $student ? $this->dailyPlan->forStudent($student) : null,
            'weak_topics' => null !== $student ? \array_slice($this->mastery->forStudent($student->getId())['weak'], 0, 3) : [],
        ]);
    }

    #[Route('/baglan', name: 'app_parent_link', methods: ['GET', 'POST'])]
    public function link(Request $request): Response
    {
        $parent = $this->parent();
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('parent_link_redeem', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            if ('1' !== $request->request->getString('veli_onayi')) {
                $this->addFlash('error', 'Bağlanmak için çocuğunun Testlig kullanımına veli olarak onay vermelisin.');

                return $this->redirectToRoute('app_parent_link');
            }
            try {
                $this->links->redeem($parent, (string) $request->request->get('code', ''), (string) $request->getClientIp(), true);
            } catch (ParentStudentLinkException $exception) {
                return $this->fail($exception);
            }
            $this->addFlash('success', 'Bağlantı kuruldu.');

            return $this->redirectToRoute('app_parent_dashboard');
        }

        return $this->render('parent/link.html.twig', [
            'parent_name' => $parent->getFirstName(),
            'has_children' => [] !== $this->query->childrenForParent($parent),
        ]);
    }

    #[Route('/cocuklar', name: 'app_parent_children', methods: ['GET'])]
    public function children(): Response
    {
        $parent = $this->parent();

        return $this->render('parent/children.html.twig', [
            'parent_name' => $parent->getFirstName(),
            'children' => $this->query->childrenForParent($parent),
        ]);
    }

    #[Route('/cocuk/{reference}', name: 'app_parent_child', methods: ['GET'], requirements: ['reference' => '[a-f0-9]{20}'])]
    public function child(Request $request, string $reference): Response
    {
        $parent = $this->parent();
        $child = $this->query->childForParent($parent, $reference);
        $student = $this->query->studentForParent($parent, $reference);
        if (null === $child || null === $student) {
            throw $this->createNotFoundException();
        }
        $period = $request->query->getString('donem', 'hafta');

        return $this->render('parent/child.html.twig', [
            'parent_name' => $parent->getFirstName(),
            'child' => $child,
            'summary' => $this->activity->forStudent($student, $this->profiles->findForUser($student)?->getGradeLevel(), $period),
            'periods' => \App\Parent\ChildActivitySummary::PERIODS,
        ]);
    }

    #[Route('/testler', name: 'app_parent_tests', methods: ['GET'])]
    public function tests(Request $request): Response
    {
        $parent = $this->parent();
        $children = $this->query->childrenForParent($parent);
        $reference = (string) $request->query->get('cocuk', '');
        if ('' === $reference && 1 === \count($children)) {
            $reference = $children[0]->reference;
        }
        $page = LenientInt::get($request->query, 'sayfa', 1);
        $summary = '' === $reference ? null : $this->query->testsForParent($parent, $reference, $page);
        if ('' !== $reference && null === $summary) {
            throw $this->createNotFoundException();
        }

        return $this->render('parent/tests.html.twig', [
            'parent_name' => $parent->getFirstName(),
            'children' => $children,
            'summary' => $summary,
        ]);
    }

    private function parent(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function fail(ParentStudentLinkException $exception): Response
    {
        if ('Çok fazla deneme. Lütfen daha sonra tekrar deneyin.' === $exception->getMessage()) {
            throw new TooManyRequestsHttpException(null, $exception->getMessage());
        }
        if ('Bu veli–öğrenci işlemi için yetkiniz yok.' === $exception->getMessage()) {
            throw $this->createAccessDeniedException();
        }
        $this->addFlash('error', $exception->getMessage());

        return $this->redirectToRoute('app_parent_link');
    }
}
