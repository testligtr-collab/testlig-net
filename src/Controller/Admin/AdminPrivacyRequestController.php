<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\PrivacyRequest;
use App\Privacy\PrivacyRequestException;
use App\Privacy\PrivacyRequestManager;
use App\Repository\PrivacyRequestRepository;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * M33 KVKK request queue. Super Admin only.
 */
final class AdminPrivacyRequestController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly PrivacyRequestRepository $requests,
        private readonly PrivacyRequestManager $manager,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/bolum/kvkk-talepleri', name: 'app_admin_privacy_requests', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function index(): Response
    {
        $this->assertSuperAdmin();

        return $this->renderAdmin('admin/privacy_requests.html.twig', [
            'requests' => $this->requests->recent(),
        ]);
    }

    #[Route('/yonetim/kvkk-talepleri/{id}/{action}', name: 'app_admin_privacy_request_close', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}', 'action' => 'anonimlestir|reddet'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function close(Request $request, string $id, string $action): Response
    {
        $this->assertSuperAdmin();
        if (!$this->isCsrfTokenValid('privacy_request_close', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        $privacyRequest = Uuid::isValid($id) ? $this->requests->find(Uuid::fromString($id)) : null;
        if (!$privacyRequest instanceof PrivacyRequest) {
            throw new NotFoundHttpException();
        }
        try {
            if ('anonimlestir' === $action) {
                if ('1' !== $request->request->getString('confirm')) {
                    throw new PrivacyRequestException('Anonimleştirme geri alınamaz; onay kutusunu işaretle.');
                }
                $this->manager->complete($this->requireActorUser(), $privacyRequest);
                $this->addFlash('success', 'Hesap anonimleştirildi ve talep kapatıldı.');
            } else {
                $this->manager->reject($this->requireActorUser(), $privacyRequest, $request->request->getString('reason'));
                $this->addFlash('success', 'Talep reddedildi.');
            }
        } catch (PrivacyRequestException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }
        $redirect = $this->redirectToRoute('app_admin_privacy_requests', [], Response::HTTP_SEE_OTHER);
        $this->applyNoStore($redirect);

        return $redirect;
    }

    private function assertSuperAdmin(): void
    {
        if (!$this->manager->canManage($this->requireActorUser())) {
            throw new AccessDeniedHttpException('Bu sayfa yalnız süper admin içindir.');
        }
    }
}
