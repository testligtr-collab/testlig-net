<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Http\LenientInt;
use App\Security\AdminPermission;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\Admin\AdminNavBuilder;
use App\Trial\TrialException;
use App\Trial\TrialMembership;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * M01 deneme üyeliği ayarı. Super Admin only.
 */
final class AdminTrialController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly TrialMembership $trial,
        private readonly ActiveVerifiedUserPolicy $actors,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/deneme-uyeligi', name: 'app_admin_trial', methods: ['GET', 'POST'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function index(Request $request): Response
    {
        $actor = $this->requireActorUser();
        if (!$this->actors->isActiveVerifiedSuperAdmin($actor)) {
            throw new AccessDeniedHttpException('Bu ayar yalnız süper admin içindir.');
        }
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('admin_trial_settings', $request->request->getString('_token'))) {
                throw new AccessDeniedHttpException('Geçersiz istek.');
            }
            try {
                $this->trial->save(
                    $actor,
                    '1' === $request->request->getString('enabled'),
                    $request->request->getString('package'),
                    LenientInt::get($request->request, 'days', 7),
                );
                $this->addFlash('success', 'Deneme üyeliği ayarı kaydedildi.');
            } catch (TrialException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }
            $response = $this->redirectToRoute('app_admin_trial', [], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($response);

            return $response;
        }

        return $this->renderAdmin('admin/trial.html.twig', [
            'settings' => $this->trial->settings(),
            'packages' => $this->trial->packageChoices(),
        ]);
    }
}
