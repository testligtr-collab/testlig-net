<?php

declare(strict_types=1);

namespace App\Controller;

use App\Controller\Admin\AdminBaseController;
use App\Dto\WorkspaceDashboardCard;
use App\Dto\WorkspaceTab;
use App\Security\AdminAuthorization;
use App\Security\HomeworkDefinitionPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\ContentWorkspaceSummary;
use App\Service\Homework\HomeworkTeacherHome;
use App\Service\Qna\QnaExpertQuery;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Read-only content-team home. It is not an alias of /yonetim.
 */
final class WorkspaceDashboardController extends AdminBaseController
{
    public const VIEW_ALL = 'hepsi';
    public const VIEW_REVIEW = 'inceleme';
    public const VIEW_QNA = 'soru-cevap';
    public const VIEW_PRODUCTION = 'uretim';

    private const QNA_LIMIT = 5;

    /** Card key => the narrower view that also shows it. Every card shows on the default view. */
    private const CARD_VIEWS = [
        'review' => self::VIEW_REVIEW,
        'qna_pending' => self::VIEW_QNA,
        'drafts' => self::VIEW_PRODUCTION,
        'published_week' => self::VIEW_PRODUCTION,
        'questions' => self::VIEW_PRODUCTION,
        'tests' => self::VIEW_PRODUCTION,
    ];

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly ContentWorkspaceSummary $workspaceSummary,
        private readonly HomeworkTeacherHome $teacherHome,
        private readonly QnaExpertQuery $qnaQuery,
        private readonly \App\Service\Homework\HomeworkTeacherSubmissionQuery $submissions,
        private readonly \Psr\Clock\ClockInterface $clock,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/calisma-alani', name: 'app_workspace_dashboard', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $actor = $this->requireActorUser();
        $canContent = $this->adminAuthorization->canViewLearningContentWorkspace($actor);
        $classrooms = $this->workspaceSummary->activeClassroomCount($actor);
        if (!$canContent && $classrooms < 1) {
            throw $this->createAccessDeniedException('Bu sayfa için yetkiniz yok.');
        }

        $home = $this->workspaceSummary->workspaceHome($actor);
        $canQna = $this->adminAuthorization->canAccessExpertQnaQueue($actor);
        $labels = [self::VIEW_ALL => 'Hepsi'];
        if ($home->canReview) {
            $labels[self::VIEW_REVIEW] = 'İnceleme';
        }
        if ($canQna) {
            $labels[self::VIEW_QNA] = 'Soru-cevap';
        }
        if ($home->canProduce) {
            $labels[self::VIEW_PRODUCTION] = 'Üretim';
        }
        $view = $request->query->has('gorunum') ? $request->query->getString('gorunum') : self::VIEW_ALL;
        if (!isset($labels[$view])) {
            throw $this->createNotFoundException('Görünüm bulunamadı.');
        }

        $tabs = [];
        foreach ($labels as $key => $label) {
            $tabs[] = new WorkspaceTab(
                $key,
                $label,
                $this->generateUrl('app_workspace_dashboard', self::VIEW_ALL === $key ? [] : ['gorunum' => $key]),
                $key === $view,
            );
        }

        $cards = $home->cards;
        $qnaRows = null;
        if ($canQna) {
            $qna = $this->qnaQuery->listForExpert($actor, 'pending', self::QNA_LIMIT);
            $qnaRows = $qna['rows'];
            $qnaCard = new WorkspaceDashboardCard(
                'qna_pending',
                'Yanıt bekleyen sorular',
                $qna['pending_count'],
                [] === $qna['assigned_subjects'] ? 'Atanmış dersiniz yok.' : 'Atandığınız derslerdeki öğrenci soruları.',
                $this->generateUrl('app_workspace_qna_index'),
            );
            $after = $home->canReview ? 'review' : 'drafts';
            $position = \count($cards);
            foreach ($cards as $index => $card) {
                if ($after === $card->key) {
                    $position = $index + 1;
                    break;
                }
            }
            array_splice($cards, $position, 0, [$qnaCard]);
        }
        $cards = array_values(array_filter(
            $cards,
            static fn (WorkspaceDashboardCard $card): bool => self::VIEW_ALL === $view || (self::CARD_VIEWS[$card->key] ?? null) === $view,
        ));

        $teacher = self::VIEW_ALL === $view ? $this->teacherHome->forActor($actor) : null;

        return $this->renderAdmin('admin/workspace_dashboard.html.twig', [
            'home' => $home,
            'cards' => $cards,
            'tabs' => \count($tabs) > 1 ? $tabs : [],
            'view' => $view,
            'teacher' => $teacher,
            'can_assign_homework' => null !== $teacher && $this->isGranted(HomeworkDefinitionPermission::PANEL),
            'qna_rows' => \in_array($view, [self::VIEW_ALL, self::VIEW_QNA], true) ? $qnaRows : null,
            'hero_art' => $this->heroArt(),
            'teacher_week' => null !== $teacher ? $this->teacherWeek($actor) : null,
            'flow_chart' => $this->flowChart($home->flow),
        ]);
    }

    /**
     * Character shown beside the greeting (decorative; panel/_hero_art.html.twig).
     */
    private function heroArt(): string
    {
        if ($this->isGranted('ROLE_MODERATOR')) {
            return 'moderator';
        }
        if ($this->isGranted('ROLE_EXPERT_TEACHER') || $this->isGranted('ROLE_HEAD_TEACHER')) {
            return 'uzman';
        }

        return 'ogretmen';
    }

    /**
     * Teacher panel week view: submissions per day this week (Mon–Sun, Europe/Istanbul) and how many
     * of the last 30 days' submissions are already evaluated. One query, teacher's own scope.
     *
     * @return array{days: list<array{label: string, count: int}>, submitted: int, evaluated: int}
     */
    private function teacherWeek(\App\Entity\User $actor): array
    {
        $zone = new \DateTimeZone('Europe/Istanbul');
        $utc = new \DateTimeZone('UTC');
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($zone);
        $monday = $now->modify('monday this week')->setTime(0, 0);
        $monthAgo = $now->modify('-30 days');
        $from = $monthAgo < $monday ? $monthAgo : $monday;
        $rows = $this->submissions->submissionsBetween($actor, $from->setTimezone($utc), $now->modify('+1 minute')->setTimezone($utc));
        $counts = array_fill(0, 7, 0);
        $submitted = 0;
        $evaluated = 0;
        foreach ($rows as $row) {
            $local = $row['submitted_at']->setTimezone($zone);
            if ($local >= $monday) {
                ++$counts[(int) $local->format('N') - 1];
            }
            if ($local >= $monthAgo) {
                ++$submitted;
                if ($row['evaluated']) {
                    ++$evaluated;
                }
            }
        }
        $days = [];
        foreach (['Pzt', 'Sal', 'Çar', 'Per', 'Cum', 'Cmt', 'Paz'] as $index => $label) {
            $days[] = ['label' => $label, 'count' => $counts[$index]];
        }

        return ['days' => $days, 'submitted' => $submitted, 'evaluated' => $evaluated];
    }

    /**
     * Content flow (draft / in review / published) as chart bars for non-teacher workspace roles.
     *
     * @param iterable<\App\Dto\WorkspaceFlowColumn> $flow
     *
     * @return list<array{label: string, count: int}>
     */
    private function flowChart(iterable $flow): array
    {
        $labels = ['draft' => 'Taslak', 'in_review' => 'İncelemede', 'published' => 'Yayında'];
        $out = [];
        foreach ($flow as $column) {
            if (isset($labels[$column->key])) {
                $out[] = ['label' => $labels[$column->key], 'count' => $column->count];
            }
        }

        return $out;
    }
}
