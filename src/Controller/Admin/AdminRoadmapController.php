<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\AdminSectionCatalog;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class AdminRoadmapController extends AdminBaseController
{
    /** @var array<string, string> */
    private const GROUP_LABELS = [
        'interactive' => 'Etkileşimli eğitim',
        'communication' => 'İletişim',
        'site' => 'Site ve yayın',
        'commerce' => 'Satış',
        'integrations' => 'Entegrasyonlar',
        'system' => 'Sistem',
        'campus' => 'Kurumlar',
    ];

    public function __construct(AdminNavBuilder $adminNavBuilder)
    {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/yol-haritasi', name: 'app_admin_roadmap', methods: ['GET'])]
    #[IsGranted(AdminPermission::ADMIN_ROADMAP_VIEW)]
    public function index(): Response
    {
        $byGroup = [];
        foreach (AdminSectionCatalog::all() as $section) {
            $groupKey = $section['group'];
            if (!isset($byGroup[$groupKey])) {
                $byGroup[$groupKey] = [
                    'key' => $groupKey,
                    'label' => self::GROUP_LABELS[$groupKey] ?? $groupKey,
                    'sections' => [],
                ];
            }
            $byGroup[$groupKey]['sections'][] = $section;
        }

        return $this->renderAdmin('admin/roadmap.html.twig', [
            'roadmap_groups' => array_values($byGroup),
            'roadmap_total' => \count(AdminSectionCatalog::all()),
        ]);
    }
}
