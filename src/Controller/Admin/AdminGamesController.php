<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\LearningContentType;
use App\Exception\AccessEntitlementException;
use App\Exception\LearningContentException;
use App\Http\LenientInt;
use App\Interactive\InteractiveAdminWorkbench;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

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
        $list = $this->workbench->list(LearningContentType::EducationalGame, LenientInt::get($request->query, 'page', 1), $request->query->all());

        return $this->renderAdmin('admin/interactive/index.html.twig', $list + [
            'kind' => 'games',
            'heading' => 'Oyunlar',
            'description' => 'Platform oyunları. Bir oyunu aç; önizle ve ayarlarını düzenle.',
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

    #[Route('/yonetim/bolum/oyunlar/toplu', name: 'app_admin_games_bulk', methods: ['POST'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function bulk(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('interactive_bulk_games', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
        }
        if ('suzgec' === $request->request->getString('kapsam')) {
            $ids = $this->workbench->filteredIds(LearningContentType::EducationalGame, $request->request->all('suzgec'));
        } else {
            $raw = $request->request->all('ids');
            $ids = array_values(array_filter($raw, static fn (mixed $id): bool => \is_string($id) && Uuid::isValid($id)));
        }
        if ([] === $ids) {
            $this->addFlash('warning', 'Önce listeden en az bir kayıt seç.');
        } elseif ('submit' === $request->request->getString('islem')) {
            $result = $this->workbench->bulkSubmit(LearningContentType::EducationalGame, $ids, $this->requireActorUser());
            $this->addFlash('success', \sprintf('%d kayıt incelemeye gönderildi.', $result['sent']).($result['skipped'] > 0 ? \sprintf(' %d kayıt taslak olmadığı ya da gönderilemediği için atlandı.', $result['skipped']) : ''));
        } elseif ('publish' === $request->request->getString('islem')) {
            $result = $this->workbench->bulkPublish(LearningContentType::EducationalGame, $ids, $this->requireActorUser());
            $message = \sprintf('%d kayıt yayımlandı.', $result['published']);
            if ($result['own'] > 0) {
                $message .= \sprintf(' %d kaydı sen hazırladığın için atlandı; onlarını başka bir yayın yetkilisi verir.', $result['own']);
            }
            if ($result['skipped'] > 0) {
                $message .= \sprintf(' %d kayıt incelemede olmadığı ya da yayın kuralını geçmediği için atlandı.', $result['skipped']);
            }
            $this->addFlash($result['published'] > 0 ? 'success' : 'warning', $message);
        } else {
            $this->addFlash('error', 'Bu toplu işlem desteklenmiyor.');
        }

        return $this->redirect($this->safeBack($request) ?? $this->generateUrl('app_admin_games'));
    }

    private function safeBack(Request $request): ?string
    {
        $back = $request->request->getString('_back');

        return 1 === preg_match('#^/yonetim/bolum/(oyunlar|simulasyonlar)(\?[^\s]*)?$#', $back) ? $back : null;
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

        $back = $this->safeBack($request);

        return null !== $back ? $this->redirect($back) : $this->redirectToRoute($detailRoute, ['id' => $id]);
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
