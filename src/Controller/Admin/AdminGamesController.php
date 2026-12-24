<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\LearningContentType;
use App\Exception\AccessEntitlementException;
use App\Exception\LearningContentException;
use App\Interactive\InteractiveAdminWorkbench;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class AdminGamesController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly InteractiveAdminWorkbench $workbench,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/bolum/oyunlar', name: 'app_admin_games', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function index(Request $request): Response
    {
        $list = $this->workbench->list(LearningContentType::EducationalGame, $request->query->getInt('page', 1));

        return $this->renderAdmin('admin/interactive/index.html.twig', $list + [
            'kind' => 'games',
            'heading' => 'Oyunlar',
            'description' => 'Platform oyun paketleri. Satırda sandbox önizleme vardır; HTML alanı yoktur.',
            'list_route' => 'app_admin_games',
            'detail_route' => 'app_admin_game',
            'create_href' => null,
        ]);
    }

    #[Route('/yonetim/bolum/oyunlar/{id}', name: 'app_admin_game', methods: ['GET'], priority: 10, requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function detail(string $id): Response
    {
        return $this->renderDetail($id, LearningContentType::EducationalGame, 'games', 'app_admin_games', 'app_admin_game');
    }

    #[Route('/yonetim/bolum/oyunlar/{id}/json', name: 'app_admin_game_json', methods: ['POST'], priority: 10, requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function saveJson(Request $request, string $id): Response
    {
        return $this->mutate($request, $id, LearningContentType::EducationalGame, 'app_admin_game', function (string $id) use ($request): void {
            $content = $this->workbench->requireInteractive($id, LearningContentType::EducationalGame);
            $this->workbench->savePayload($content, $this->requireActorUser(), (string) $request->request->get('payload_json', ''));
            $this->addFlash('success', 'Paket kaydedildi.');
        });
    }

    #[Route('/yonetim/bolum/oyunlar/{id}/klonla', name: 'app_admin_game_clone', methods: ['POST'], priority: 10, requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function cloneRevision(Request $request, string $id): Response
    {
        return $this->mutate($request, $id, LearningContentType::EducationalGame, 'app_admin_game', function (string $id): void {
            $content = $this->workbench->requireInteractive($id, LearningContentType::EducationalGame);
            $this->workbench->cloneDraft($content, $this->requireActorUser());
            $this->addFlash('success', 'Yeni taslak sürüm açıldı.');
        });
    }

    #[Route('/yonetim/bolum/oyunlar/{id}/incelemeye-gonder', name: 'app_admin_game_submit', methods: ['POST'], priority: 10, requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function submit(Request $request, string $id): Response
    {
        return $this->mutate($request, $id, LearningContentType::EducationalGame, 'app_admin_game', function (string $id): void {
            $content = $this->workbench->requireInteractive($id, LearningContentType::EducationalGame);
            $this->workbench->submit($content, $this->requireActorUser());
            $this->addFlash('success', 'İncelemeye gönderildi.');
        });
    }

    #[Route('/yonetim/bolum/oyunlar/{id}/yayimla', name: 'app_admin_game_publish', methods: ['POST'], priority: 10, requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function publish(Request $request, string $id): Response
    {
        return $this->mutate($request, $id, LearningContentType::EducationalGame, 'app_admin_game', function (string $id): void {
            $content = $this->workbench->requireInteractive($id, LearningContentType::EducationalGame);
            $this->workbench->publish($content, $this->requireActorUser());
            $this->addFlash('success', 'Yayımlandı.');
        });
    }

    #[Route('/yonetim/bolum/oyunlar/{id}/geri-cek', name: 'app_admin_game_unpublish', methods: ['POST'], priority: 10, requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function unpublish(Request $request, string $id): Response
    {
        return $this->mutate($request, $id, LearningContentType::EducationalGame, 'app_admin_game', function (string $id): void {
            $content = $this->workbench->requireInteractive($id, LearningContentType::EducationalGame);
            $this->workbench->unpublish($content, $this->requireActorUser());
            $this->addFlash('success', 'Yayından çekildi.');
        });
    }

    #[Route('/yonetim/bolum/oyunlar/{id}/kazanim', name: 'app_admin_game_outcome', methods: ['POST'], priority: 10, requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function bindOutcome(Request $request, string $id): Response
    {
        return $this->mutate($request, $id, LearningContentType::EducationalGame, 'app_admin_game', function (string $id) use ($request): void {
            $content = $this->workbench->requireInteractive($id, LearningContentType::EducationalGame);
            $code = (string) $request->request->get('outcome_code', '');
            $bound = '' === $code
                ? $this->workbench->applySuggestedOutcome($content, $this->requireActorUser())
                : $this->workbench->applyOutcomeCode($content, $this->requireActorUser(), $code);
            $this->addFlash($bound ? 'success' : 'error', $bound ? 'Kazanım bağlandı.' : 'Bağlanabilir yayımlı kazanım yok.');
        });
    }

    /**
     * @param callable(string): void $action
     */
    private function mutate(Request $request, string $id, LearningContentType $type, string $detailRoute, callable $action): Response
    {
        if (!$this->isCsrfTokenValid('interactive_admin_'.$id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
        }
        try {
            $this->workbench->requireInteractive($id, $type);
            $action($id);
        } catch (LearningContentException $e) {
            $this->addFlash('error', $e->getMessage());
        } catch (AccessEntitlementException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute($detailRoute, ['id' => $id]);
    }

    private function renderDetail(string $id, LearningContentType $type, string $kind, string $listRoute, string $detailRoute): Response
    {
        try {
            $content = $this->workbench->requireInteractive($id, $type);
        } catch (LearningContentException) {
            throw $this->createNotFoundException();
        }

        return $this->renderAdmin('admin/interactive/detail.html.twig', [
            'kind' => $kind,
            'heading' => LearningContentType::EducationalGame === $type ? 'Oyun paketi' : 'Simülasyon paketi',
            'list_route' => $listRoute,
            'detail_route' => $detailRoute,
            'row' => $this->workbench->detail($content),
            'csrf_id' => 'interactive_admin_'.$id,
        ]);
    }
}
