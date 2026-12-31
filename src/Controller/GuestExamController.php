<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Assessment;
use App\Entity\GuestExamRun;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\RequiresFeature;
use App\GuestExam\GuestExam;
use App\GuestExam\GuestExamException;
use App\Http\LenientInt;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * M02 misafir denemesi: public pages; the whole route group is behind the guest_exam flag.
 */
#[Route('/deneme-sinavi')]
#[RequiresFeature(FeatureFlag::GuestExam)]
final class GuestExamController extends AbstractController
{
    private const CODE = '[a-f0-9]{32}';

    public function __construct(
        private readonly GuestExam $guestExam,
        #[Autowire(service: 'limiter.guest_exam_start')]
        private readonly RateLimiterFactory $startLimiter,
    ) {
    }

    #[Route('', name: 'app_guest_exam_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('guest_exam/index.html.twig', ['tests' => $this->guestExam->catalog()]);
    }

    #[Route('/{code}/basla', name: 'app_guest_exam_start', methods: ['POST'], requirements: ['code' => self::CODE])]
    public function start(Request $request, string $code): Response
    {
        $assessment = $this->requireTest($code);
        if (!$this->isCsrfTokenValid('guest-exam', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException();
        }
        // Each start can create a stored run, so one address may not start unlimited runs.
        $limit = $this->startLimiter->create('ip:'.(string) $request->getClientIp())->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException($limit->getRetryAfter()->getTimestamp() - time());
        }
        $started = $this->guestExam->start($assessment, $this->token($request));
        $response = $this->redirectToRoute('app_guest_exam_solve', ['code' => $code, 's' => 1]);
        $this->setCookie($request, $response, $started['token']);

        return $response;
    }

    #[Route('/{code}/coz', name: 'app_guest_exam_solve', methods: ['GET'], requirements: ['code' => self::CODE])]
    public function solve(Request $request, string $code): Response
    {
        $assessment = $this->requireTest($code);
        $run = $this->runFor($request, $assessment);
        if (null === $run) {
            return $this->redirectToRoute('app_guest_exam_index');
        }
        if ($run->isFinished()) {
            return $this->redirectToRoute('app_guest_exam_result', ['code' => $code]);
        }

        return $this->render('guest_exam/solve.html.twig', [
            'code' => $code,
            'title' => $run->getRevision()->getTitle(),
            'question' => $this->guestExam->question($run, max(1, LenientInt::get($request->query, 's', 1))),
        ]);
    }

    #[Route('/{code}/cevap', name: 'app_guest_exam_answer', methods: ['POST'], requirements: ['code' => self::CODE])]
    public function answer(Request $request, string $code): Response
    {
        $assessment = $this->requireTest($code);
        if (!$this->isCsrfTokenValid('guest-exam', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException();
        }
        $run = $this->runFor($request, $assessment);
        if (null === $run) {
            return $this->redirectToRoute('app_guest_exam_index');
        }
        $position = max(1, LenientInt::get($request->request, 'position', 1));
        $choice = $request->request->get('choice');
        try {
            if (!\is_string($choice) || !ctype_digit($choice)) {
                throw new GuestExamException('Önce bir seçenek işaretle.');
            }
            $this->guestExam->choose($run, $position, (int) $choice);
        } catch (GuestExamException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_guest_exam_solve', ['code' => $code, 's' => $position]);
        }
        $next = min($position + 1, $run->getItemCount());

        return $this->redirectToRoute('app_guest_exam_solve', ['code' => $code, 's' => $next]);
    }

    #[Route('/{code}/bitir', name: 'app_guest_exam_finish', methods: ['POST'], requirements: ['code' => self::CODE])]
    public function finish(Request $request, string $code): Response
    {
        $assessment = $this->requireTest($code);
        if (!$this->isCsrfTokenValid('guest-exam', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException();
        }
        $run = $this->runFor($request, $assessment);
        if (null === $run) {
            return $this->redirectToRoute('app_guest_exam_index');
        }
        $this->guestExam->finish($run);

        return $this->redirectToRoute('app_guest_exam_result', ['code' => $code]);
    }

    #[Route('/{code}/sonuc', name: 'app_guest_exam_result', methods: ['GET'], requirements: ['code' => self::CODE])]
    public function result(Request $request, string $code): Response
    {
        $assessment = $this->requireTest($code);
        $run = $this->runFor($request, $assessment);
        if (null === $run || !$run->isFinished()) {
            return $this->redirectToRoute('app_guest_exam_index');
        }

        return $this->render('guest_exam/result.html.twig', [
            'result' => $this->guestExam->result($run),
            'claimed' => null !== $run->getClaimResult(),
        ]);
    }

    private function requireTest(string $code): Assessment
    {
        $assessment = $this->guestExam->find($code);
        if (!$assessment instanceof Assessment) {
            throw $this->createNotFoundException();
        }

        return $assessment;
    }

    private function runFor(Request $request, Assessment $assessment): ?GuestExamRun
    {
        $run = $this->guestExam->runFor($this->token($request));
        if (null === $run || !$run->getAssessment()->getId()->equals($assessment->getId())) {
            return null;
        }

        return $run;
    }

    private function token(Request $request): ?string
    {
        $token = $request->cookies->get(GuestExam::COOKIE);

        return \is_string($token) ? $token : null;
    }

    private function setCookie(Request $request, RedirectResponse $response, string $token): void
    {
        $response->headers->setCookie(Cookie::create(GuestExam::COOKIE, $token, new \DateTimeImmutable(GuestExam::RUN_TTL), '/', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX));
    }
}
