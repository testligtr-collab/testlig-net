<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Classroom;
use App\Entity\Institution;
use App\Entity\User;
use App\Enum\ClassroomStatus;
use App\Enum\InstitutionMembershipRole;
use App\Report\National\NationalReportBuilder;
use App\Report\National\NationalReportFilter;
use App\Report\National\NationalReportOptions;
use App\Report\National\NationalReportScope;
use App\Service\InstitutionDeliveryReport;
use App\Service\InstitutionWorkspaceGate;
use App\Service\InvitationCodeDigestHasher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Başarı raporu for an institution (owner/manager: its own classrooms) and for a teacher (only the
 * classrooms they teach now). Same body, Excel and print page as the Türkiye-wide report; the scope
 * is always taken from the signed-in user, never from the query.
 */
#[IsGranted('ROLE_USER')]
final class ScopedReportController extends AbstractController
{
    public function __construct(
        private readonly NationalReportBuilder $builder,
        private readonly NationalReportOptions $options,
        private readonly InstitutionDeliveryReport $teacherScope,
        private readonly InstitutionWorkspaceGate $gate,
        private readonly InvitationCodeDigestHasher $hasher,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/kurum/raporlar/basari', name: 'app_institution_achievement_report', methods: ['GET'])]
    #[Route('/kurum/raporlar/basari.xlsx', name: 'app_institution_achievement_report_xlsx', methods: ['GET'], defaults: ['_out' => 'xlsx'])]
    #[Route('/kurum/raporlar/basari/yazdir', name: 'app_institution_achievement_report_print', methods: ['GET'], defaults: ['_out' => 'print'])]
    public function institution(Request $request, string $_out = 'html'): Response
    {
        [$institution, $frame] = $this->institutionScope();
        $classrooms = $this->institutionClassrooms($institution);
        $names = [];
        $choices = [];
        $refToId = [];
        foreach ($classrooms as $classroom) {
            $hex = bin2hex($classroom->getId()->toBinary());
            $ref = $this->hasher->workspaceReference('classroom', $classroom->getId());
            $names[$hex] = $classroom->getName();
            $refToId[$ref] = $classroom->getId();
            $choices[] = ['value' => $ref, 'label' => $classroom->getName()];
        }

        $branchId = $this->uuid($request->query->getString('sube'));
        $branches = $this->options->branches($institution->getId());
        if (null !== $branchId && !\in_array($branchId->toRfc4122(), array_column($branches, 'value'), true)) {
            throw new NotFoundHttpException('Not Found');
        }
        $scopeIds = [];
        if (null !== $branchId) {
            $inBranch = $this->options->branchClassroomHexIds($institution->getId(), $branchId);
            $names = array_intersect_key($names, array_flip($inBranch));
            $scopeIds = array_map(static fn (string $hex): Uuid => Uuid::fromBinary((string) hex2bin($hex)), array_keys($names));
            if ([] === $scopeIds) {
                $scopeIds = [Uuid::v7()];
            }
        }
        $classRef = strtolower($request->query->getString('sinif'));
        if ('' !== $classRef) {
            if (!isset($refToId[$classRef])) {
                throw new NotFoundHttpException('Not Found');
            }
            $scopeIds = [$refToId[$classRef]];
        }

        $filter = NationalReportFilter::fromRequest($request, false);
        $filter = new NationalReportFilter(null, null, null, null, $filter->subjectId, $filter->unitId, $filter->outcomeId, $filter->assessmentId, $filter->from, $filter->to);
        $scope = new NationalReportScope($institution->getId(), $scopeIds);
        $report = $this->builder->buildScoped($filter, $scope, '' === $classRef ? $names : [], false, $institution->getName());

        $query = $filter->toQuery() + array_filter(['sube' => $branchId?->toRfc4122() ?? '', 'sinif' => $classRef]);
        if ('xlsx' === $_out) {
            return $this->builder->xlsxResponse($report, 'kurum-basari-raporu.xlsx');
        }
        if ('print' === $_out) {
            return $this->printPage($report, 'Kurum başarı raporu', $this->generateUrl('app_institution_achievement_report', $query));
        }

        return $this->noStore($this->render('institution/achievement_report.html.twig', $frame + [
            'nav' => 'mastery_report',
            'report' => $report,
            'query' => $query,
            'choices' => [
                'branches' => $branches,
                'classrooms' => $choices,
                'subjects' => $this->options->subjects(null),
                'units' => $this->options->units($filter->subjectId, null),
                'outcomes' => $this->options->outcomes($filter->unitId),
                'assessments' => $this->options->assessmentsForInstitution($institution->getId()),
            ],
        ]));
    }

    #[Route('/ogretmen/raporlar', name: 'app_teacher_achievement_report', methods: ['GET'])]
    #[Route('/ogretmen/raporlar.xlsx', name: 'app_teacher_achievement_report_xlsx', methods: ['GET'], defaults: ['_out' => 'xlsx'])]
    #[Route('/ogretmen/raporlar/yazdir', name: 'app_teacher_achievement_report_print', methods: ['GET'], defaults: ['_out' => 'print'])]
    public function teacher(Request $request, string $_out = 'html'): Response
    {
        $user = $this->account();
        $cards = $this->teacherScope->teacherClassrooms($user);
        // A teacher may hold only an institution membership; anyone else with no class may not open it.
        if ([] === $cards && !$this->isGranted('ROLE_TEACHER')) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }
        $classRef = strtolower($request->query->getString('sinif'));
        $selected = null;
        $choices = [];
        foreach ($cards as $card) {
            $choices[] = ['value' => $card->reference, 'label' => $card->label.' · '.$card->institutionName];
            if ('' === $classRef && null === $selected) {
                $selected = $card->reference;
            }
        }
        if ('' !== $classRef) {
            $selected = $classRef;
        }
        $classroom = null === $selected ? null : $this->teacherScope->teacherClassroom($user, $selected);
        if ('' !== $classRef && !$classroom instanceof Classroom) {
            throw new NotFoundHttpException('Not Found');
        }

        $filter = NationalReportFilter::fromRequest($request, false);
        $filter = new NationalReportFilter(null, null, null, null, $filter->subjectId, $filter->unitId, $filter->outcomeId, $filter->assessmentId, $filter->from, $filter->to);
        $report = null;
        $students = [];
        $studentId = $this->uuid($request->query->getString('ogrenci'));
        if ($classroom instanceof Classroom) {
            $students = $this->options->studentsOf([$classroom->getId()]);
            if (null !== $studentId && !\in_array($studentId->toRfc4122(), array_column($students, 'value'), true)) {
                throw new NotFoundHttpException('Not Found');
            }
            $scope = new NationalReportScope($classroom->getInstitution()->getId(), [$classroom->getId()], $studentId);
            $label = $classroom->getName();
            if (null !== $studentId) {
                foreach ($students as $option) {
                    if ($option['value'] === $studentId->toRfc4122()) {
                        $label .= ' · '.$option['label'];
                    }
                }
            }
            $report = $this->builder->buildScoped($filter, $scope, [], true, $label);
        }

        $query = $filter->toQuery() + array_filter(['sinif' => $selected ?? '', 'ogrenci' => $studentId?->toRfc4122() ?? '']);
        if (null !== $report && 'xlsx' === $_out) {
            return $this->builder->xlsxResponse($report, 'sinif-basari-raporu.xlsx');
        }
        if (null !== $report && 'print' === $_out) {
            return $this->printPage($report, 'Sınıf başarı raporu', $this->generateUrl('app_teacher_achievement_report', $query));
        }
        if ('html' !== $_out) {
            throw new NotFoundHttpException('Not Found');
        }

        return $this->noStore($this->render('teacher/achievement_report.html.twig', [
            'report' => $report,
            'query' => $query,
            'student_href' => $this->generateUrl('app_teacher_achievement_report', ['sinif' => $selected ?? '']).'&ogrenci=__ID__',
            'choices' => [
                'classrooms' => $choices,
                'students' => $students,
                'subjects' => $this->options->subjects(null),
                'units' => $this->options->units($filter->subjectId, null),
                'outcomes' => $this->options->outcomes($filter->unitId),
                'assessments' => $classroom instanceof Classroom ? $this->options->assessmentsForInstitution($classroom->getInstitution()->getId()) : [],
            ],
        ]));
    }

    /**
     * @param array<string, mixed> $report
     */
    private function printPage(array $report, string $title, string $back): Response
    {
        return $this->noStore($this->render('report/national_print.html.twig', ['report' => $report, 'title' => $title, 'back_href' => $back]));
    }

    private function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * @return list<Classroom>
     */
    private function institutionClassrooms(Institution $institution): array
    {
        /** @var list<Classroom> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('c')->from(Classroom::class, 'c')
            ->andWhere('c.institution = :i')->andWhere('c.status = :s')
            ->setParameter('i', $institution->getId(), 'uuid')->setParameter('s', ClassroomStatus::Active)
            ->orderBy('c.gradeLevel', 'ASC')->addOrderBy('c.name', 'ASC')
            ->getQuery()->getResult();

        return $rows;
    }

    /**
     * @return array{0: Institution, 1: array<string, mixed>}
     */
    private function institutionScope(): array
    {
        $decision = $this->gate->resolve($this->account());
        $selected = $decision->selected;
        if (InstitutionWorkspaceGate::PANEL !== $decision->outcome || null === $selected
            || !\in_array($selected->getRole(), [InstitutionMembershipRole::Owner, InstitutionMembershipRole::Manager], true)) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }

        return [$selected->getInstitution(), [
            'institution_name' => $selected->getInstitution()->getName(),
            'role_label' => InstitutionWorkspaceGate::roleLabel($selected->getRole()->value),
            'can_switch' => \count($decision->options) > 1,
            'options' => $decision->options,
        ]];
    }

    private function account(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }

        return $user;
    }

    private function uuid(string $value): ?Uuid
    {
        $value = trim($value);

        return '' !== $value && Uuid::isValid($value) ? Uuid::fromString($value) : null;
    }
}
