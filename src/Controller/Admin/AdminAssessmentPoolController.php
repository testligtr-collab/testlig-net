<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Assessment;
use App\Entity\AssessmentRevision;
use App\Enum\AssessmentScope;
use App\Enum\AssessmentStatus;
use App\Enum\GradeLevel;
use App\Http\LenientInt;
use App\Question\Pool\AssessmentPoolCopier;
use App\Question\Pool\QuestionPoolCopier;
use App\Question\Pool\QuestionPoolCopyException;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * "Kurum testleri" (Hüseyin, 31.12.2026): Super Admin copies a good published institution or
 * teacher test into the platform pool, reusing questions that are already there ("zaten var").
 */
final class AdminAssessmentPoolController extends AdminBaseController
{
    private const PER_PAGE = 20;

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly EntityManagerInterface $entityManager,
        private readonly AssessmentPoolCopier $copier,
        private readonly QuestionPoolCopier $questionCopier,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/testler/kurum-testleri', name: 'app_admin_test_pool_sources', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_TEST_VIEW)]
    public function index(Request $request): Response
    {
        $this->assertSuperAdmin();
        $grade = GradeLevel::tryFrom(LenientInt::get($request->query, 'sinif'));
        $search = mb_substr(trim($request->query->getString('q')), 0, 80);
        $page = max(1, LenientInt::get($request->query, 'sayfa', 1));
        $qb = $this->entityManager->createQueryBuilder()
            ->from(Assessment::class, 'a')
            ->innerJoin('a.institution', 'i')
            ->innerJoin(AssessmentRevision::class, 'r', 'WITH', 'r.assessment = a AND r.revisionNumber = a.publishedRevisionNumber')
            ->andWhere('a.scope = :scope')->setParameter('scope', AssessmentScope::Institution)
            ->andWhere('a.status = :status')->setParameter('status', AssessmentStatus::Published);
        if ($grade instanceof GradeLevel) {
            $qb->andWhere('a.gradeLevel = :grade')->setParameter('grade', $grade);
        }
        if ('' !== $search) {
            $qb->andWhere('r.title LIKE :q OR i.name LIKE :q')->setParameter('q', '%'.addcslashes($search, '%_\\').'%');
        }
        $total = (int) (clone $qb)->select('COUNT(a.id)')->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);
        /** @var list<array<string, mixed>> $rows */
        $rows = $qb->select('a.id AS id', 'a.gradeLevel AS grade', 'a.publishedAt AS publishedAt', 'i.name AS institution', 'r.title AS title', 'r.id AS revisionId')
            ->orderBy('a.publishedAt', 'DESC')
            ->setFirstResult(($page - 1) * self::PER_PAGE)->setMaxResults(self::PER_PAGE)
            ->getQuery()->getArrayResult();
        $items = [];
        foreach ($rows as $r) {
            $revisionId = $r['revisionId'] instanceof Uuid ? $r['revisionId'] : Uuid::fromBinary((string) $r['revisionId']);
            $items[] = [
                'id' => ($r['id'] instanceof Uuid ? $r['id'] : Uuid::fromBinary((string) $r['id']))->toRfc4122(),
                'title' => (string) $r['title'],
                'grade' => $r['grade'] instanceof GradeLevel ? $r['grade']->value : (int) $r['grade'],
                'institution' => (string) $r['institution'],
                'questions' => (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM assessment_items WHERE assessment_revision_id = ?', [$revisionId->toBinary()], [\Doctrine\DBAL\ParameterType::BINARY]),
            ];
        }

        return $this->renderAdmin('admin/tests/pool_sources.html.twig', [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'filter' => ['sinif' => $grade?->value, 'q' => $search],
        ]);
    }

    #[Route('/yonetim/testler/kurum-testleri/{id}/kopyala', name: 'app_admin_test_pool_copy', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['POST'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_TEST_VIEW)]
    public function copy(Request $request, string $id): Response
    {
        $this->assertSuperAdmin();
        if (!$this->isCsrfTokenValid('admin_test_pool_copy', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        $source = Uuid::isValid($id) ? $this->entityManager->find(Assessment::class, Uuid::fromString($id)) : null;
        if (!$source instanceof Assessment || AssessmentScope::Institution !== $source->getScope()) {
            throw new NotFoundHttpException('Not Found');
        }
        try {
            $result = $this->copier->copyToPlatform($this->requireActorUser(), $source);
        } catch (QuestionPoolCopyException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_admin_test_pool_sources');
        }
        if ('waiting' === $result['status']) {
            $this->addFlash('success', \sprintf(
                'Sorular hazırlanıyor: %d soru havuza taslak olarak kopyalandı, %d soru havuzda zaten vardı. Havuzdaki %d taslak soruyu yayımlayınca testi tekrar kopyala.',
                $result['copied'],
                $result['reused'],
                $result['drafts'],
            ));

            return $this->redirectToRoute('app_admin_question_pool_sources');
        }
        $assessment = $result['assessment'];
        if (!$assessment instanceof Assessment) {
            throw new NotFoundHttpException('Not Found');
        }
        $this->addFlash('exists' === $result['status'] ? 'error' : 'success', 'exists' === $result['status']
            ? 'Bu test havuzda zaten var; tekrar kopyalanmadı.'
            : 'Test havuza taslak olarak kopyalandı. Gözden geçirip yayımlayabilirsin.');

        return $this->redirectToRoute('app_admin_test_show', ['id' => $assessment->getId()->toRfc4122()]);
    }

    private function assertSuperAdmin(): void
    {
        if (!$this->questionCopier->canCopy($this->requireActorUser())) {
            throw new AccessDeniedHttpException('Bu sayfa yalnız süper admin içindir.');
        }
    }
}
