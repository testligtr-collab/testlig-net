<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Privacy\PersonalDataExport;
use App\Privacy\PrivacyRequestException;
use App\Privacy\PrivacyRequestManager;
use App\Repository\PrivacyRequestRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * M33 KVKK self service: download my data, ask for my account to be erased.
 */
#[IsGranted('ROLE_USER')]
final class AccountPrivacyController extends AbstractController
{
    public function __construct(
        private readonly PersonalDataExport $export,
        private readonly PrivacyRequestManager $requests,
        private readonly PrivacyRequestRepository $repository,
    ) {
    }

    #[Route('/hesabim/kisisel-verilerim', name: 'app_account_privacy', methods: ['GET'])]
    public function show(): Response
    {
        $user = $this->account();
        $response = $this->render('account/privacy.html.twig', [
            'latest' => $this->repository->latestFor($user),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    #[Route('/hesabim/kisisel-verilerim/indir', name: 'app_account_privacy_export', methods: ['POST'])]
    public function download(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('account_privacy_export', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        $user = $this->account();
        $data = $this->export->forUser($user);
        $this->requests->recordExport($user);
        $response = new JsonResponse($data, Response::HTTP_OK, [], false);
        $response->setEncodingOptions(\JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'testlig-verilerim.json'));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    #[Route('/hesabim/kisisel-verilerim/silme-talebi', name: 'app_account_privacy_erasure', methods: ['POST'])]
    public function erasure(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('account_privacy_erasure', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        if ('1' !== $request->request->getString('confirm')) {
            $this->addFlash('error', 'Talep için onay kutusunu işaretle.');

            return $this->redirectToRoute('app_account_privacy');
        }
        try {
            $this->requests->requestErasure($this->account(), $request->request->getString('note'));
            $this->addFlash('success', 'Silme talebin alındı. İncelenip sonuçlandığında hesabın kapatılacak.');
        } catch (PrivacyRequestException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_account_privacy');
    }

    private function account(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
