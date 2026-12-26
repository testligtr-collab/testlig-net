<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\SiteCmsItem;
use App\Enum\SiteCmsKind;
use App\Exception\SiteCmsException;
use App\Repository\SiteCmsItemRepository;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\SiteCms\SiteCmsManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin management for FAQ, footer links, and homepage featured cards.
 */
#[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
final class AdminSiteCmsController extends AdminBaseController
{
    private const ID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly SiteCmsManager $manager,
        private readonly SiteCmsItemRepository $items,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/bolum/sss', name: 'app_admin_faq', methods: ['GET'], priority: 10)]
    public function faq(): Response
    {
        return $this->screen(SiteCmsKind::Faq);
    }

    #[Route('/yonetim/bolum/sss', name: 'app_admin_faq_create', methods: ['POST'], priority: 10)]
    public function faqCreate(Request $request): Response
    {
        return $this->create(SiteCmsKind::Faq, $request, 'app_admin_faq');
    }

    #[Route('/yonetim/bolum/site-kartlari', name: 'app_admin_site_cards', methods: ['GET'], priority: 10)]
    public function cards(Request $request): Response
    {
        return $this->screen($this->cardKind($request));
    }

    #[Route('/yonetim/bolum/site-kartlari', name: 'app_admin_site_cards_create', methods: ['POST'], priority: 10)]
    public function cardsCreate(Request $request): Response
    {
        $kind = $this->cardKind($request);

        return $this->create($kind, $request, 'app_admin_site_cards', ['tur' => $kind->value]);
    }

    #[Route('/yonetim/bolum/site-icerik/{id}/guncelle', name: 'app_admin_site_cms_update', methods: ['POST'], requirements: ['id' => self::ID], priority: 10)]
    public function update(string $id, Request $request): Response
    {
        return $this->mutate($id, $request, 'admin_site_cms_update', function (Uuid $actor, Uuid $itemId) use ($request): void {
            $this->manager->update($actor, $itemId, $request->request->getString('title'), $request->request->getString('body'), $request->request->getString('href'));
        });
    }

    #[Route('/yonetim/bolum/site-icerik/{id}/yayimla', name: 'app_admin_site_cms_publish', methods: ['POST'], requirements: ['id' => self::ID], priority: 10)]
    public function publish(string $id, Request $request): Response
    {
        return $this->mutate($id, $request, 'admin_site_cms_publish', function (Uuid $actor, Uuid $itemId): void {
            $this->manager->publish($actor, $itemId);
        });
    }

    #[Route('/yonetim/bolum/site-icerik/{id}/kaldir', name: 'app_admin_site_cms_unpublish', methods: ['POST'], requirements: ['id' => self::ID], priority: 10)]
    public function unpublish(string $id, Request $request): Response
    {
        return $this->mutate($id, $request, 'admin_site_cms_unpublish', function (Uuid $actor, Uuid $itemId): void {
            $this->manager->unpublish($actor, $itemId);
        });
    }

    #[Route('/yonetim/bolum/site-icerik/{id}/sira', name: 'app_admin_site_cms_move', methods: ['POST'], requirements: ['id' => self::ID], priority: 10)]
    public function move(string $id, Request $request): Response
    {
        return $this->mutate($id, $request, 'admin_site_cms_move', function (Uuid $actor, Uuid $itemId) use ($request): void {
            $this->manager->move($actor, $itemId, $request->request->getString('yon'));
        });
    }

    private function screen(SiteCmsKind $kind, ?string $error = null): Response
    {
        return $this->renderAdmin('admin/site_cms/index.html.twig', [
            'kind' => $kind,
            'items' => $this->items->listAdmin($kind),
            'error_message' => $error,
        ]);
    }

    /**
     * @param array<string, string> $routeParams
     */
    private function create(SiteCmsKind $kind, Request $request, string $route, array $routeParams = []): Response
    {
        if (!$this->isCsrfTokenValid('admin_site_cms_create', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            $this->manager->create(
                $this->requireActorId(),
                $kind,
                $request->request->getString('title'),
                $request->request->getString('body'),
                $request->request->getString('href'),
            );
        } catch (SiteCmsException $exception) {
            if ('Bu işlem için yetkiniz yok.' === $exception->getMessage()) {
                throw $this->createAccessDeniedException();
            }

            return $this->screen($kind, $exception->getMessage());
        }
        $this->addFlash('success', 'Kayıt taslak olarak eklendi.');

        return $this->redirectToRoute($route, $routeParams);
    }

    /**
     * @param callable(Uuid, Uuid): void $action
     */
    private function mutate(string $id, Request $request, string $csrf, callable $action): Response
    {
        if (!$this->isCsrfTokenValid($csrf, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $itemId = Uuid::fromString($id);
        $item = $this->items->find($itemId);
        if (!$item instanceof SiteCmsItem) {
            throw $this->createNotFoundException();
        }
        try {
            $action($this->requireActorId(), $itemId);
        } catch (SiteCmsException $exception) {
            if ('Kayıt bulunamadı.' === $exception->getMessage()) {
                throw $this->createNotFoundException();
            }
            if ('Bu işlem için yetkiniz yok.' === $exception->getMessage()) {
                throw $this->createAccessDeniedException();
            }

            return $this->screen($item->getKind(), $exception->getMessage());
        }
        $this->addFlash('success', 'Kayıt güncellendi.');
        if (SiteCmsKind::Faq === $item->getKind()) {
            return $this->redirectToRoute('app_admin_faq');
        }

        return $this->redirectToRoute('app_admin_site_cards', ['tur' => $item->getKind()->value]);
    }

    private function cardKind(Request $request): SiteCmsKind
    {
        $raw = $request->query->getString('tur', $request->request->getString('tur', SiteCmsKind::Footer->value));

        return match ($raw) {
            SiteCmsKind::Featured->value => SiteCmsKind::Featured,
            default => SiteCmsKind::Footer,
        };
    }
}
