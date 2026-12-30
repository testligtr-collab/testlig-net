<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Question;
use App\Entity\QuestionRevision;
use App\Enum\GradeLevel;
use App\Enum\QuestionScope;
use App\Enum\QuestionStatus;
use App\Http\LenientInt;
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
 * Görev 83 PR D: Super Admin reviews published institution questions and copies the
 * good ones into the platform "Soru havuzu".
 */
final class AdminQuestionPoolController extends AdminBaseController
{
    private const PER_PAGE = 20;

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly EntityManagerInterface $entityManager,
        private readonly QuestionPoolCopier $copier,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/sorular/kurum-sorulari', name: 'app_admin_question_pool_sources', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_QUESTION_VIEW)]
    public function index(Request $request): Response
    {
        $this->assertSuperAdmin();
        $institutionId = $request->query->getString('kurum');
        $grade = GradeLevel::tryFrom(LenientInt::get($request->query, 'sinif'));
        $search = mb_substr(trim($request->query->getString('q')), 0, 80);
        $page = max(1, LenientInt::get($request->query, 'sayfa', 1));

        $qb = $this->entityManager->createQueryBuilder()
            ->from(Question::class, 'q')
            ->innerJoin('q.institution', 'i')
            ->innerJoin('q.subject', 's')
            ->innerJoin(QuestionRevision::class, 'r', 'WITH', 'r.question = q AND r.revisionNumber = q.currentRevisionNumber')
            ->andWhere('q.scope = :scope')->setParameter('scope', QuestionScope::Institution)
            ->andWhere('q.status = :status')->setParameter('status', QuestionStatus::Published);
        if (Uuid::isValid($institutionId)) {
            $qb->andWhere('i.id = :inst')->setParameter('inst', Uuid::fromString($institutionId), 'uuid');
        }
        if ($grade instanceof GradeLevel) {
            $qb->andWhere('q.gradeLevel = :grade')->setParameter('grade', $grade);
        }
        if ('' !== $search) {
            $qb->andWhere('q.code LIKE :q OR r.stemContent LIKE :q OR s.name LIKE :q')->setParameter('q', '%'.addcslashes($search, '%_\\').'%');
        }
        $total = (int) (clone $qb)->select('COUNT(q.id)')->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);
        /** @var list<array<string, mixed>> $rows */
        $rows = $qb->select('q.id AS id', 'q.code AS code', 'q.gradeLevel AS grade', 'q.publishedAt AS publishedAt', 'i.name AS institution', 's.name AS subject', 'r.stemContent AS stem')
            ->orderBy('q.publishedAt', 'DESC')
            ->setFirstResult(($page - 1) * self::PER_PAGE)->setMaxResults(self::PER_PAGE)
            ->getQuery()->getArrayResult();

        $copied = [];
        $ids = array_map(static fn (array $r): string => 'kopya:kurum:'.self::uuid($r['id'])->toRfc4122(), $rows);
        if ([] !== $ids) {
            $refs = $this->entityManager->getConnection()->fetchFirstColumn(
                'SELECT source_reference FROM question_revisions WHERE source_reference IN (?)',
                [$ids],
                [\Doctrine\DBAL\ArrayParameterType::STRING],
            );
            foreach ($refs as $ref) {
                $copied[(string) $ref] = true;
            }
        }
        $items = [];
        foreach ($rows as $r) {
            $id = self::uuid($r['id'])->toRfc4122();
            $stem = $r['stem'];
            if (\is_string($stem)) {
                $stem = json_decode($stem, true);
            }
            $items[] = [
                'id' => $id,
                'code' => (string) $r['code'],
                'grade' => $r['grade'] instanceof GradeLevel ? $r['grade']->value : (int) $r['grade'],
                'institution' => (string) $r['institution'],
                'subject' => (string) $r['subject'],
                'stem' => self::stemText(\is_array($stem) ? $stem : []),
                'publishedAt' => $r['publishedAt'],
                'copied' => isset($copied['kopya:kurum:'.$id]),
            ];
        }
        /** @var list<array{id: mixed, name: string}> $institutions */
        $institutions = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT i.id AS id', 'i.name AS name')
            ->from(Question::class, 'q')->innerJoin('q.institution', 'i')
            ->andWhere('q.scope = :scope')->setParameter('scope', QuestionScope::Institution)
            ->andWhere('q.status = :status')->setParameter('status', QuestionStatus::Published)
            ->orderBy('i.name', 'ASC')->getQuery()->getArrayResult();

        return $this->renderAdmin('admin/questions/pool_sources.html.twig', [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'institutions' => array_map(static fn (array $i): array => ['id' => self::uuid($i['id'])->toRfc4122(), 'name' => $i['name']], $institutions),
            'filter' => ['kurum' => Uuid::isValid($institutionId) ? $institutionId : '', 'sinif' => $grade?->value, 'q' => $search],
        ]);
    }

    #[Route('/yonetim/sorular/kurum-sorulari/{id}/kopyala', name: 'app_admin_question_pool_copy', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['POST'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_QUESTION_VIEW)]
    public function copy(Request $request, string $id): Response
    {
        $this->assertSuperAdmin();
        if (!$this->isCsrfTokenValid('admin_question_pool_copy', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        $source = Uuid::isValid($id) ? $this->entityManager->find(Question::class, Uuid::fromString($id)) : null;
        if (!$source instanceof Question || QuestionScope::Institution !== $source->getScope()) {
            throw new NotFoundHttpException('Not Found');
        }
        try {
            $copy = $this->copier->copyToPlatform($this->requireActorUser(), $source);
        } catch (QuestionPoolCopyException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_admin_question_pool_sources');
        }
        $this->addFlash('success', 'Soru havuza taslak olarak kopyalandı. Gözden geçirip yayımlayabilirsin.');

        return $this->redirectToRoute('app_admin_question_show', ['id' => $copy->getId()->toRfc4122()]);
    }

    private static function uuid(mixed $value): Uuid
    {
        return $value instanceof Uuid ? $value : Uuid::fromBinary((string) $value);
    }

    private function assertSuperAdmin(): void
    {
        if (!$this->copier->canCopy($this->requireActorUser())) {
            throw new AccessDeniedHttpException('Bu sayfa yalnız süper admin içindir.');
        }
    }

    /**
     * @param array<mixed> $document
     */
    private static function stemText(array $document): string
    {
        $parts = [];
        foreach (\is_array($document['blocks'] ?? null) ? $document['blocks'] : [] as $block) {
            if (\is_array($block) && \is_string($block['text'] ?? null) && '' !== trim($block['text'])) {
                $parts[] = trim($block['text']);
            }
        }

        return mb_substr(implode(' ', $parts), 0, 220);
    }
}
