<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Classroom;
use App\Entity\User;
use App\Enum\ClassroomStatus;
use App\Enum\InstitutionMembershipRole;
use App\Report\ClassroomMasteryQuery;
use App\Report\StudentMasteryQuery;
use App\Service\InstitutionDeliveryReport;
use App\Service\InstitutionWorkspaceGate;
use App\Service\InvitationCodeDigestHasher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Görev 84 PR C/D: classroom outcome reports for the classroom's teacher and for the
 * institution owner/manager. Every classroom is checked against the viewer's scope.
 */
#[IsGranted('ROLE_USER')]
final class ClassroomMasteryReportController extends AbstractController
{
    public function __construct(
        private readonly ClassroomMasteryQuery $mastery,
        private readonly InstitutionDeliveryReport $teacherScope,
        private readonly InstitutionWorkspaceGate $gate,
        private readonly InvitationCodeDigestHasher $hasher,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/ogretmen/siniflar/{reference}/rapor.{_format}', name: 'app_teacher_classroom_report', methods: ['GET'], requirements: ['reference' => '[0-9a-f]{20}', '_format' => 'html|csv'], defaults: ['_format' => 'html'])]
    public function teacher(string $reference, string $_format): Response
    {
        $classroom = $this->teacherScope->teacherClassroom($this->account(), $reference);
        if (!$classroom instanceof Classroom) {
            throw new NotFoundHttpException('Not Found');
        }
        $report = $this->mastery->forClassroom($classroom->getId());
        if ('csv' === $_format) {
            return $this->csv($classroom, $report);
        }

        return $this->render('teacher/classroom_report.html.twig', [
            'classroom' => $classroom,
            'reference' => strtolower($reference),
            'report' => $report,
            'min_group' => ClassroomMasteryQuery::MIN_GROUP,
            'weak_below' => StudentMasteryQuery::WEAK_BELOW,
        ]);
    }

    #[Route('/kurum/raporlar/kazanimlar', name: 'app_institution_mastery_report', methods: ['GET'])]
    public function institution(Request $request): Response
    {
        [$institution, $frame] = $this->institutionScope();
        /** @var list<Classroom> $classrooms */
        $classrooms = $this->entityManager->createQueryBuilder()
            ->select('c')->from(Classroom::class, 'c')
            ->andWhere('c.institution = :i')->andWhere('c.status = :s')
            ->setParameter('i', $institution->getId(), 'uuid')->setParameter('s', ClassroomStatus::Active)
            ->orderBy('c.gradeLevel', 'ASC')->addOrderBy('c.name', 'ASC')
            ->getQuery()->getResult();
        $summaries = $this->mastery->summaries(array_map(static fn (Classroom $c) => $c->getId(), $classrooms));
        $cards = [];
        $selected = null;
        $wanted = strtolower($request->query->getString('sinif'));
        foreach ($classrooms as $classroom) {
            $ref = $this->hasher->workspaceReference('classroom', $classroom->getId());
            $sum = $summaries[bin2hex($classroom->getId()->toBinary())] ?? ['students' => 0, 'withData' => 0, 'percent' => null];
            $cards[] = ['reference' => $ref, 'name' => $classroom->getName(), 'grade' => $classroom->getGradeLevel()->value] + $sum;
            if ('' !== $wanted && hash_equals($ref, $wanted)) {
                $selected = $classroom;
            }
        }
        if ('' !== $wanted && null === $selected) {
            throw new NotFoundHttpException('Not Found');
        }
        if ($selected instanceof Classroom && 'csv' === $request->query->getString('bicim')) {
            return $this->csv($selected, $this->mastery->forClassroom($selected->getId()));
        }

        return $this->render('institution/mastery_report.html.twig', $frame + [
            'nav' => 'mastery_report',
            'cards' => $cards,
            'selected' => $selected,
            'selected_reference' => $wanted,
            'report' => $selected instanceof Classroom ? $this->mastery->forClassroom($selected->getId()) : null,
            'min_group' => ClassroomMasteryQuery::MIN_GROUP,
            'weak_below' => StudentMasteryQuery::WEAK_BELOW,
        ]);
    }

    /**
     * @param array{outcomes: list<array{subject: string, code: ?string, description: string, students: int, correct: int, total: int, percent: ?int, suppressed: bool}>, students: list<array{name: string, correct: int, total: int, percent: ?int, weak: int}>, studentCount: int, studentsWithData: int} $report
     */
    private function csv(Classroom $classroom, array $report): Response
    {
        $clean = static fn (string $v): string => '"'.str_replace('"', '""', ltrim($v, "=+@-\t\r")).'"';
        $lines = ["\xEF\xBB\xBF".'"Bölüm";"Ders / öğrenci";"Kazanım";"Açıklama";"Öğrenci";"Doğru";"Toplam";"Yüzde"'];
        foreach ($report['outcomes'] as $o) {
            $lines[] = implode(';', [$clean('Kazanım'), $clean($o['subject']), $clean((string) $o['code']), $clean($o['description']), $o['students'], $o['suppressed'] ? '' : $o['correct'], $o['suppressed'] ? '' : $o['total'], $o['suppressed'] ? $clean('yeterli veri yok') : (string) $o['percent']]);
        }
        foreach ($report['students'] as $s) {
            $lines[] = implode(';', [$clean('Öğrenci'), $clean($s['name']), '', $clean('zayıf kazanım: '.$s['weak']), '', $s['correct'], $s['total'], null === $s['percent'] ? '' : (string) $s['percent']]);
        }
        $response = new Response(implode("\n", $lines)."\n");
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'kazanim-raporu.csv', 'kazanim-raporu.csv'));

        return $response;
    }

    /**
     * @return array{0: \App\Entity\Institution, 1: array<string, mixed>}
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
}
