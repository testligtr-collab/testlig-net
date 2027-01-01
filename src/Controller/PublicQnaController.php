<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\QnaContentReportReason;
use App\Enum\QnaContentReportTarget;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\RequiresFeature;
use App\Http\LenientInt;
use App\Repository\QnaPublicPublicationRepository;
use App\Service\Admin\AdminPagination;
use App\Service\Qna\PublicQnaShowcaseQuery;
use App\Service\Qna\QnaContentReportManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Visitor-facing editorial Q&A showcase (/soru-cevap and /soru-cevap/{slug}).
 * No authentication required, no private source/user metadata exposed, and strict no-store caching
 * so hidden/unpublished content never persists in caches.
 */
#[RequiresFeature(FeatureFlag::PublicQna)]
final class PublicQnaController extends AbstractController
{
    public function __construct(
        private readonly PublicQnaShowcaseQuery $showcaseQuery,
        private readonly QnaPublicPublicationRepository $publications,
        private readonly QnaContentReportManager $reportManager,
    ) {
    }

    #[Route('/soru-cevap', name: 'app_public_qna_index', methods: ['GET'], priority: 10)]
    public function index(Request $request): Response
    {
        $pageNumber = AdminPagination::normalizePage(LenientInt::get($request->query, 'sayfa', 1));
        $subjectParam = trim($request->query->getString('ders'));
        $activeSubjectSlug = '' !== $subjectParam ? mb_strtolower($subjectParam, 'UTF-8') : null;

        $grade = GradeLevel::tryFrom(LenientInt::get($request->query, 'sinif'));
        if (null !== $grade && $grade->value > 8) {
            $grade = null;
        }
        $search = mb_substr(trim($request->query->getString('q')), 0, 80);
        $sort = 'eski' === $request->query->getString('sirala') ? 'old' : 'new';
        $page = $this->showcaseQuery->listPublished($pageNumber, $activeSubjectSlug, $grade, $search, $sort);
        $canonical = null !== $activeSubjectSlug
            ? $this->generateUrl('app_public_qna_index', ['ders' => $activeSubjectSlug], UrlGeneratorInterface::ABSOLUTE_URL)
            : $this->generateUrl('app_public_qna_index', [], UrlGeneratorInterface::ABSOLUTE_URL);

        $response = $this->render('public_qna/index.html.twig', [
            'page' => $page,
            'active_subject' => $activeSubjectSlug ?? '',
            'active_grade' => $grade?->value,
            'search' => $search,
            'sort' => 'old' === $sort ? 'eski' : 'yeni',
            'canonical_url' => $canonical,
        ]);

        return $this->applyNoStore($response);
    }

    #[Route(
        '/soru-cevap/{slug}',
        name: 'app_public_qna_show',
        methods: ['GET'],
        requirements: ['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*'],
        priority: 10,
    )]
    public function show(string $slug): Response
    {
        $item = $this->showcaseQuery->findPublishedBySlug($slug);
        if (null === $item) {
            throw new NotFoundHttpException('Soru-cevap yayını bulunamadı.');
        }

        $canonical = $this->generateUrl('app_public_qna_show', ['slug' => $item->slug], UrlGeneratorInterface::ABSOLUTE_URL);
        $user = $this->getUser();
        $signedIn = $user instanceof User;
        $alreadyReported = false;
        if ($signedIn) {
            $publication = $this->publications->findOneBySlug($item->slug);
            $alreadyReported = null !== $publication
                && $this->reportManager->alreadyReported($user, $publication->getQuestion(), QnaContentReportTarget::Question);
        }

        $response = $this->render('public_qna/show.html.twig', [
            'item' => $item,
            'canonical_url' => $canonical,
            'signed_in' => $signedIn,
            'can_report' => $signedIn,
            'already_reported' => $alreadyReported,
            'report_reasons' => QnaContentReportReason::cases(),
            'report_error' => null,
            'csrf_report_id' => 'public_qna_report_'.$item->slug,
            'note_max' => 500,
        ]);

        return $this->applyNoStore($response);
    }

    private function applyNoStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
