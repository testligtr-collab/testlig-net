<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\RoleSectionSettingsManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Yönetim › Rol bölümleri: kısıtlı yöneticilerin (moderatör, baş ve uzman öğretmen) hangi bölümlerde
 * çalışacağını Süper Yönetici açıp kapatır.
 */
final class AdminRoleSectionsController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly RoleSectionSettingsManager $manager,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/rol-bolumleri', name: 'app_admin_role_sections', methods: ['GET'])]
    #[IsGranted(AdminPermission::ADMIN_ROLE_SECTIONS_MANAGE)]
    public function index(): Response
    {
        $response = $this->renderAdmin('admin/role_sections/index.html.twig', [
            'roles' => $this->manager->roles(),
            'rows' => $this->manager->matrix(),
        ]);
        $this->applyNoStore($response);

        return $response;
    }

    #[Route('/yonetim/rol-bolumleri', name: 'app_admin_role_sections_save', methods: ['POST'])]
    #[IsGranted(AdminPermission::ADMIN_ROLE_SECTIONS_MANAGE)]
    public function save(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('role_sections', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Oturum doğrulaması başarısız.');
        }
        $actor = $this->requireActorUser();
        if ('reset' === $request->request->getString('action')) {
            $count = $this->manager->resetToDefault($actor);
            $this->addFlash('success', 0 === $count ? 'Ayarlar zaten varsayılandaydı.' : 'Bütün bölümler yeniden açıldı.');
        } else {
            $raw = $request->request->all()['open'] ?? [];
            $count = $this->manager->save($actor, \is_array($raw) ? $raw : []);
            $this->addFlash('success', 0 === $count ? 'Değişiklik yok.' : 'Rol bölümleri kaydedildi.');
        }
        $redirect = $this->redirectToRoute('app_admin_role_sections');
        $this->applyNoStore($redirect);

        return $redirect;
    }
}
