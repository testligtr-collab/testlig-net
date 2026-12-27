<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Security\AdminAuthorization;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\AdminReviewQueue;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * M07 editör paneli: "Onay kuyruğu" for SuperAdmin, Admin, head/expert teachers and moderators.
 */
final class AdminReviewQueueController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly AdminReviewQueue $queue,
        private readonly AdminAuthorization $authorization,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/inceleme-kuyrugu', name: 'app_admin_review_queue', methods: ['GET'])]
    #[IsGranted(AdminPermission::ADMIN_REVIEW_QUEUE_VIEW)]
    public function __invoke(Request $request): Response
    {
        $actor = $this->requireActorUser();
        if (!$this->authorization->canViewReviewQueue($actor)) {
            throw $this->createAccessDeniedException();
        }
        $kind = $request->query->getString('tur');
        $kind = \in_array($kind, AdminReviewQueue::KINDS, true) ? $kind : '';
        $queue = $this->queue->forActor($actor, '' === $kind ? null : $kind);
        $selectedKey = $request->query->getString('sec');
        $selected = null;
        foreach ($queue['rows'] as $row) {
            if ($row['key'] === $selectedKey) {
                $selected = $row;
                break;
            }
        }
        if (null === $selected) {
            foreach ($queue['rows'] as $row) {
                if (!$row['own']) {
                    $selected = $row;
                    break;
                }
            }
        }
        $selected ??= $queue['rows'][0] ?? null;
        $response = $this->renderAdmin('admin/review_queue.html.twig', [
            'queue' => $queue,
            'kind' => $kind,
            'selected' => $selected,
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
