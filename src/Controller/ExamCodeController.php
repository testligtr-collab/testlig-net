<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\GuestExamRun;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\RequiresFeature;
use App\GuestExam\ExamCodeEntry;
use App\GuestExam\GuestExam;
use App\GuestExam\GuestExamException;
use App\Http\LenientInt;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * M02 kodla sınav: public pages for a pupil without an account. Behind the code_exam flag.
 */
#[Route('/sinav-kodu')]
#[RequiresFeature(FeatureFlag::CodeExam)]
final class ExamCodeController extends AbstractController
{
    private const CSRF = 'code-exam';

    public function __construct(
        private readonly ExamCodeEntry $entry,
        private readonly GuestExam $guestExam,
    ) {
    }

    #[Route('', name: 'app_code_exam_enter', methods: ['GET', 'POST'])]
    public function enter(Request $request): Response
    {
        $error = null;
        $values = ['code' => mb_substr(strtoupper(trim($request->query->getString('kod'))), 0, 16), 'name' => ''];
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
                throw new AccessDeniedHttpException('Geçersiz istek.');
            }
            $values = [
                'code' => mb_substr(trim($request->request->getString('code')), 0, 16),
                'name' => mb_substr(trim($request->request->getString('name')), 0, 80),
            ];
            try {
                $started = $this->entry->start($values['code'], $values['name'], 'ip:'.(string) $request->getClientIp());
                $response = $this->redirectToRoute('app_code_exam_solve', ['s' => 1]);
                $response->headers->setCookie(Cookie::create(
                    ExamCodeEntry::COOKIE,
                    $started['token'],
                    new \DateTimeImmutable(GuestExam::RUN_TTL),
                    '/sinav-kodu',
                    null,
                    $request->isSecure(),
                    true,
                    false,
                    Cookie::SAMESITE_LAX,
                ));

                return $this->noStore($response);
            } catch (GuestExamException $exception) {
                $error = $exception->getMessage();
            }
        }

        $response = $this->render('exam_code/enter.html.twig', ['error' => $error, 'values' => $values]);
        if (null !== $error) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->noStore($response);
    }

    #[Route('/coz', name: 'app_code_exam_solve', methods: ['GET'])]
    public function solve(Request $request): Response
    {
        $run = $this->run($request);
        if (null === $run) {
            return $this->redirectToRoute('app_code_exam_enter');
        }
        if ($run->isFinished()) {
            return $this->redirectToRoute('app_code_exam_result');
        }

        return $this->noStore($this->render('exam_code/solve.html.twig', [
            'title' => $run->getRevision()->getTitle(),
            'name' => $run->getDisplayName(),
            'question' => $this->guestExam->question($run, LenientInt::get($request->query, 's', 1)),
        ]));
    }

    #[Route('/cevap', name: 'app_code_exam_answer', methods: ['POST'])]
    public function answer(Request $request): Response
    {
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        $run = $this->run($request);
        if (null === $run) {
            return $this->redirectToRoute('app_code_exam_enter');
        }
        if ($run->isFinished()) {
            return $this->redirectToRoute('app_code_exam_result');
        }
        $position = max(1, LenientInt::get($request->request, 'position', 1));
        try {
            $this->guestExam->choose($run, $position, LenientInt::get($request->request, 'choice'));
        } catch (GuestExamException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_code_exam_solve', ['s' => $position]);
        }

        return $this->redirectToRoute('app_code_exam_solve', ['s' => min($position + 1, max(1, $run->getItemCount()))]);
    }

    #[Route('/bitir', name: 'app_code_exam_finish', methods: ['POST'])]
    public function finish(Request $request): Response
    {
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        $run = $this->run($request);
        if (null === $run) {
            return $this->redirectToRoute('app_code_exam_enter');
        }
        $this->guestExam->finish($run);

        return $this->redirectToRoute('app_code_exam_result');
    }

    #[Route('/sonuc', name: 'app_code_exam_result', methods: ['GET'])]
    public function result(Request $request): Response
    {
        $run = $this->entry->runFor($this->token($request));
        if (null === $run || !$run->isFinished()) {
            return $this->redirectToRoute('app_code_exam_enter');
        }

        return $this->noStore($this->render('exam_code/result.html.twig', [
            'name' => $run->getDisplayName(),
            'result' => $this->guestExam->result($run),
        ]));
    }

    /**
     * The pupil's run. Once the code is revoked or the assignment closes, an unfinished run is
     * closed with the answers given so far.
     */
    private function run(Request $request): ?GuestExamRun
    {
        $run = $this->entry->runFor($this->token($request));
        if (null === $run) {
            return null;
        }
        $code = $run->getAccessCode();
        if (!$run->isFinished() && (null === $code || $code->isRevoked() || !$this->entry->isOpen($code->getDelivery()))) {
            $this->guestExam->finish($run);
        }

        return $run;
    }

    private function token(Request $request): ?string
    {
        $token = $request->cookies->get(ExamCodeEntry::COOKIE);

        return \is_string($token) ? $token : null;
    }

    private function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
