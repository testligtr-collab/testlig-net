<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Enum\QnaContentReportReason;
use App\Enum\QnaContentReportTarget;
use App\Exception\QnaException;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\RequiresFeature;
use App\Repository\QnaPublicPublicationRepository;
use App\Service\Qna\PublicQnaShowcaseQuery;
use App\Service\Qna\QnaContentReportManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Signed-in showcase complaint. Anonymous GET stays cookie-free; this POST requires a session.
 */
#[RequiresFeature(FeatureFlag::PublicQna)]
final class PublicQnaReportController extends AbstractController
{
    private const CSRF_PREFIX = 'public_qna_report_';

    public function __construct(
        private readonly PublicQnaShowcaseQuery $showcaseQuery,
        private readonly QnaPublicPublicationRepository $publications,
        private readonly QnaContentReportManager $reportManager,
    ) {
    }

    #[Route(
        '/soru-cevap/{slug}/bildir',
        name: 'app_public_qna_report',
        methods: ['POST'],
        requirements: ['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*'],
        priority: 11,
    )]
    public function report(Request $request, string $slug): Response
    {
        $item = $this->showcaseQuery->findPublishedBySlug($slug);
        if (null === $item) {
            throw new NotFoundHttpException('Soru-cevap yayını bulunamadı.');
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->redirectToRoute('app_login');
        }

        if (!$this->isCsrfTokenValid(self::CSRF_PREFIX.$item->slug, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }

        try {
            $this->reportManager->reportPublishedShowcase(
                $user,
                $item->slug,
                $request->request->getString('reason'),
                $request->request->getString('note'),
            );
            $this->addFlash('success', 'Bildirimin alındı. İnceleme kuyruğuna eklendi.');

            return $this->redirectToRoute('app_public_qna_show', ['slug' => $item->slug], Response::HTTP_SEE_OTHER);
        } catch (QnaException $exception) {
            if (QnaException::REASON_UNAUTHORIZED === $exception->getReason()) {
                throw new AccessDeniedHttpException('Bu işlem için yetkiniz yok.');
            }
            if (QnaException::REASON_PUBLICATION_NOT_FOUND === $exception->getReason()) {
                throw new NotFoundHttpException('Soru-cevap yayını bulunamadı.');
            }

            $status = QnaException::REASON_RATE_LIMITED === $exception->getReason()
                ? Response::HTTP_TOO_MANY_REQUESTS
                : Response::HTTP_UNPROCESSABLE_ENTITY;

            $canonical = $this->generateUrl('app_public_qna_show', ['slug' => $item->slug], UrlGeneratorInterface::ABSOLUTE_URL);
            $publication = $this->publications->findOneBySlug($item->slug);
            $alreadyReported = null !== $publication
                && $this->reportManager->alreadyReported($user, $publication->getQuestion(), QnaContentReportTarget::Question);

            $response = $this->render('public_qna/show.html.twig', [
                'item' => $item,
                'canonical_url' => $canonical,
                'can_report' => true,
                'already_reported' => $alreadyReported,
                'report_reasons' => QnaContentReportReason::cases(),
                'report_error' => $exception->getMessage(),
                'csrf_report_id' => self::CSRF_PREFIX.$item->slug,
                'note_max' => 500,
                'signed_in' => true,
            ], new Response(status: $status));
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('Pragma', 'no-cache');

            return $response;
        }
    }
}
