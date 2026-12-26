<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Exception\VideoLibraryException;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\VideoLibraryManager;
use App\Service\VideoLibraryQuery;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin independent YouTube/Vimeo catalog. File upload is out of scope.
 */
#[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
final class AdminVideoLibraryController extends AdminBaseController
{
    private const ID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly VideoLibraryManager $manager,
        private readonly VideoLibraryQuery $query,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/bolum/video-katalog', name: 'app_admin_video_library', methods: ['GET'], priority: 10)]
    public function index(): Response
    {
        return $this->screen();
    }

    #[Route('/yonetim/bolum/video-katalog', name: 'app_admin_video_library_create', methods: ['POST'], priority: 10)]
    public function create(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_video_library_create', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            $this->manager->create(
                $this->requireActorId(),
                $request->request->getString('title'),
                $request->request->getString('description'),
                $request->request->getString('url'),
                $request->request->getString('topic_id'),
            );
        } catch (VideoLibraryException $exception) {
            if ('Bu işlem için yetkiniz yok.' === $exception->getMessage()) {
                throw $this->createAccessDeniedException();
            }

            return $this->screen($exception->getMessage());
        }
        $this->addFlash('success', 'Video taslak olarak eklendi.');

        return $this->redirectToRoute('app_admin_video_library');
    }

    #[Route('/yonetim/bolum/video-katalog/{id}/yayimla', name: 'app_admin_video_library_publish', methods: ['POST'], requirements: ['id' => self::ID], priority: 10)]
    public function publish(string $id, Request $request): Response
    {
        return $this->mutate($id, $request, 'admin_video_library_publish', function (Uuid $actor, Uuid $itemId): void {
            $this->manager->publish($actor, $itemId);
        });
    }

    #[Route('/yonetim/bolum/video-katalog/{id}/kaldir', name: 'app_admin_video_library_unpublish', methods: ['POST'], requirements: ['id' => self::ID], priority: 10)]
    public function unpublish(string $id, Request $request): Response
    {
        return $this->mutate($id, $request, 'admin_video_library_unpublish', function (Uuid $actor, Uuid $itemId): void {
            $this->manager->unpublish($actor, $itemId);
        });
    }

    private function screen(?string $error = null): Response
    {
        return $this->renderAdmin('admin/videos/catalog.html.twig', [
            'rows' => $this->query->adminRows(),
            'topics' => $this->query->topicChoices(),
            'error_message' => $error,
        ]);
    }

    /**
     * @param callable(Uuid, Uuid): void $action
     */
    private function mutate(string $id, Request $request, string $csrf, callable $action): Response
    {
        if (!$this->isCsrfTokenValid($csrf, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            $action($this->requireActorId(), Uuid::fromString($id));
        } catch (VideoLibraryException $exception) {
            if ('Kayıt bulunamadı.' === $exception->getMessage()) {
                throw $this->createNotFoundException();
            }
            if ('Bu işlem için yetkiniz yok.' === $exception->getMessage()) {
                throw $this->createAccessDeniedException();
            }

            return $this->screen($exception->getMessage());
        }
        $this->addFlash('success', 'Kayıt güncellendi.');

        return $this->redirectToRoute('app_admin_video_library');
    }
}
