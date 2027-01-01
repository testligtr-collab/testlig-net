<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\User;
use App\Enum\UserRole;
use App\Presentation\AdminGreetingName;
use App\Presentation\AdminIconCatalog;
use App\Presentation\WorkspaceRoleLabels;
use App\Security\AdminAuthorization;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Builds permission-filtered admin sidebar / mobile nav items.
 *
 * Group labels are presentation only. An item appears only when the existing
 * AdminAuthorization gate already allows that surface.
 */
final class AdminNavBuilder
{
    /**
     * Single source of admin (non-workspace) group order. Item append order in
     * {@see build()} does not control menu order.
     *
     * @var list<array{id: string, label: string, tone: string, ids: list<string>}>
     */
    private const ADMIN_GROUPS = [
        ['id' => 'overview', 'label' => 'Panel', 'tone' => 'panel', 'ids' => ['dashboard']],
        ['id' => 'people', 'label' => 'Kişiler', 'tone' => 'people', 'ids' => ['users', 'teachers', 'teacher_applications', 'role_permissions', 'role_sections', 'teacher_profile', 'content_production']],
        ['id' => 'campus', 'label' => 'Kurumlar', 'tone' => 'campus', 'ids' => ['institutions', 'institution_applications', 'branches', 'academic_years', 'classes', 'classrooms']],
        ['id' => 'learning', 'label' => 'Eğitim içeriği', 'tone' => 'learn', 'ids' => ['catalog', 'curriculum', 'learning_contents', 'questions', 'tests', 'review_queue', 'assignments', 'games', 'simulations']],
        ['id' => 'media', 'label' => 'Medya', 'tone' => 'media', 'ids' => ['documents', 'document_queue', 'videos', 'video_catalog', 'storage']],
        ['id' => 'qna', 'label' => 'Soru-Cevap', 'tone' => 'qna', 'ids' => ['qna', 'qna_moderation', 'qna_publications', 'qna_expert_assignments']],
        ['id' => 'site', 'label' => 'Site ve yayın', 'tone' => 'site', 'ids' => ['home_sections', 'hero_slider', 'menu_footer', 'pages', 'faq', 'site_cards', 'news', 'blog', 'seo']],
        ['id' => 'sales', 'label' => 'Satış', 'tone' => 'sales', 'ids' => ['packages', 'offers', 'orders', 'subscriptions', 'licenses', 'trial']],
        ['id' => 'finance', 'label' => 'Finans', 'tone' => 'finance', 'ids' => ['payments', 'webhooks', 'reconciliations']],
        ['id' => 'support', 'label' => 'Destek', 'tone' => 'support', 'ids' => ['support', 'tigi', 'notifications', 'contact_support']],
        ['id' => 'system', 'label' => 'Sistem', 'tone' => 'system', 'ids' => ['system', 'school_list', 'platform_settings', 'auth_methods', 'google_login', 'microsoft_login', 'data_imports', 'reports', 'audit', 'privacy_requests', 'role_preview']],
    ];

    /** @var array<string, string> */
    private const ADMIN_LABELS = [
        'role_permissions' => 'Rol ve izinler',
        'qna' => 'Gelen sorular',
        'qna_moderation' => 'Moderasyon',
        'qna_publications' => 'Vitrin yayınları',
        'qna_expert_assignments' => 'Uzman atamaları',
        'contact_support' => 'İletişim ayarları',
        'notifications' => 'Bildirimler',
        'storage' => 'Depolama',
        'audit' => 'Denetim kayıtları',
        'learning_contents' => 'Öğrenme içerikleri',
        'questions' => 'Soru havuzu',
        'tests' => 'Test ve sınavlar',
        'review_queue' => 'Onay kuyruğu',
        'system' => 'Sistem durumu',
        'teacher_profile' => 'Öğretmen profilleri',
        'webhooks' => 'Webhook kuyruğu',
        'assignments' => 'Ödevler',
        'feedback' => 'Geri bildirimler',
    ];

    public function __construct(
        private readonly AdminAuthorization $adminAuthorization,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly RequestStack $requestStack,
        private readonly AdminIconCatalog $icons,
        private readonly ContentWorkspaceSummary $workspaceSummary,
        private readonly AdminGreetingName $greetingName,
        private readonly RoleHierarchyInterface $roleHierarchy,
        private readonly AdminTeacherApplicationQuery $teacherApplications,
        private readonly AdminInstitutionApplicationQuery $institutionApplications,
    ) {
    }

    /**
     * @return array{
     *     nav_items: list<array{id: string, label: string, href: string, current: bool, icon: string, stage: string, badge: int|null}>,
     *     nav_sections: list<array{id: string, label: string, tone: string, open: bool, items: list<array{id: string, label: string, href: string, current: bool, icon: string, stage: string, badge: int|null}>}>,
     *     mobile_nav: list<array{id: string, label: string, href: string, current: bool, icon: string, stage: string, badge: int|null}>,
     *     panel_role_label: string,
     *     display_name: string,
     *     greeting_name: string,
     *     avatar_initials: string,
     *     workspace_shell: bool
     * }
     */
    public function build(User $actor): array
    {
        $currentPath = $this->requestStack->getCurrentRequest()?->getPathInfo() ?? '';
        $isSa = $this->adminAuthorization->canOperatePayments($actor);
        $canAudit = $this->adminAuthorization->canViewSecurityAudit($actor);
        $canShell = $this->adminAuthorization->canAccessAdminShell($actor);
        $canContent = $this->adminAuthorization->canViewLearningContentWorkspace($actor);
        $classroomCount = $this->workspaceSummary->activeClassroomCount($actor);
        $canCurriculum = $this->adminAuthorization->canViewCurriculum($actor);
        $canTigi = $this->adminAuthorization->canManageTigi($actor);
        $workspaceShell = !$canShell && ($canContent || $canCurriculum || $canTigi || $classroomCount > 0);

        $canUsers = $this->adminAuthorization->canViewUsers($actor);
        $canInstitutions = $this->adminAuthorization->canViewInstitutions($actor);

        $items = [];
        if ($canShell) {
            $items[] = $this->item('dashboard', 'Panel', 'app_admin_dashboard', $currentPath, null, true, 'home');
            $items[] = $this->item('roadmap', 'Yol haritası', 'app_admin_roadmap', $currentPath, '/yonetim/yol-haritasi');
        } elseif ($workspaceShell) {
            $items[] = $this->item('dashboard', 'Çalışma alanı', 'app_workspace_dashboard', $currentPath);
        }

        if ($canUsers) {
            $items[] = $this->item('users', 'Kullanıcılar', 'app_admin_users', $currentPath, '/yonetim/kullanicilar');
            $items[] = $this->item('teachers', 'Öğretmenler', 'app_admin_teachers', $currentPath, '/yonetim/ogretmenler', false, 'users');
        }
        if ($this->adminAuthorization->canManageModulePermissions($actor)) {
            $items[] = $this->item('role_permissions', 'Rol ve izinler', 'app_admin_module_permissions', $currentPath, '/yonetim/rol-yetkileri', false, 'users');
        }
        if ($this->adminAuthorization->canManageRoleSections($actor)) {
            $items[] = $this->item('role_sections', 'Rol bölümleri', 'app_admin_role_sections', $currentPath, '/yonetim/rol-bolumleri', false, 'users');
        }
        if ($this->adminAuthorization->canManageMemberships($actor)) {
            $teacherPending = $this->teacherApplications->pendingCount();
            $institutionPending = $this->institutionApplications->pendingCount();
            $items[] = $this->item(
                'teacher_applications',
                'Öğretmen başvuruları',
                'app_admin_teacher_applications',
                $currentPath,
                '/yonetim/ogretmen-basvurulari',
                false,
                'users',
                $teacherPending > 0 ? $teacherPending : null,
            );
            $items[] = $this->item(
                'institution_applications',
                'Kurum başvuruları',
                'app_admin_institution_applications',
                $currentPath,
                '/yonetim/kurum-basvurulari',
                false,
                'institutions',
                $institutionPending > 0 ? $institutionPending : null,
            );
        }
        if ($canInstitutions) {
            $items[] = $this->item('institutions', 'Kurumlar', 'app_admin_institutions', $currentPath, '/yonetim/kurumlar');
        }
        if ($this->adminAuthorization->canViewBranches($actor)) {
            $items[] = $this->item('branches', 'Şubeler', 'app_admin_branches', $currentPath, '/yonetim/subeler', false, 'institutions');
        }
        if ($this->adminAuthorization->canViewAcademicYears($actor)) {
            $items[] = $this->item('academic_years', 'Akademik yıllar', 'app_admin_academic_years', $currentPath, '/yonetim/akademik-yillar', false, 'calendar');
        }
        if ($this->adminAuthorization->canViewClassrooms($actor)) {
            $items[] = $this->item('classes', 'Sınıflar', 'app_admin_classrooms', $currentPath, '/yonetim/siniflar', false, 'classrooms');
        }

        $canCatalog = $this->adminAuthorization->canViewCatalog($actor);
        if ($canCatalog) {
            $items[] = $this->item('catalog', 'Öğrenci kataloğu', 'app_admin_catalog', $currentPath, '/yonetim/mufredat', false, 'catalog');
        }
        if ($canCurriculum) {
            $item = $this->item('curriculum', 'Müfredat Yönetimi', 'app_admin_curriculum', $currentPath, '/yonetim/programlar', false, 'catalog');
            if (!$canCatalog && !$item['current'] && ('/yonetim/mufredat' === $currentPath || str_starts_with($currentPath, '/yonetim/mufredat/'))) {
                $item['current'] = true;
            }
            $items[] = $item;
        }

        if ($this->adminAuthorization->canViewLearningContentWorkspace($actor)) {
            $items[] = $this->item('learning_contents', 'Öğrenme içerikleri', 'app_admin_learning_contents', $currentPath, '/yonetim/icerikler');
        }

        if ($this->adminAuthorization->canViewQuestionBank($actor)) {
            $items[] = $this->item('questions', 'Soru havuzu', 'app_admin_questions', $currentPath, '/yonetim/sorular');
        }

        if ($this->adminAuthorization->canViewTestBank($actor)) {
            $items[] = $this->item('tests', 'Test ve sınavlar', 'app_admin_tests', $currentPath, '/yonetim/testler');
        }
        if ($this->adminAuthorization->canViewReviewQueue($actor)) {
            $items[] = $this->item('review_queue', 'Onay kuyruğu', 'app_admin_review_queue', $currentPath, '/yonetim/inceleme-kuyrugu', false, 'audit');
        }
        if ($workspaceShell && $this->adminAuthorization->canAccessExpertQnaQueue($actor)) {
            $items[] = $this->item('qna', 'Soru-Cevap', 'app_workspace_qna_index', $currentPath, '/calisma-alani/soru-cevap', false, 'questions');
        }
        if ($this->adminAuthorization->canManageNews($actor)) {
            $items[] = $this->item('news', 'Haberler', 'app_admin_news', $currentPath, '/yonetim/haberler', false, 'media_page');
            $items[] = $this->item('blog', 'Blog', 'app_admin_blog', $currentPath, '/yonetim/blog', false, 'media_page');
        }
        if ($classroomCount > 0) {
            $items[] = $this->item('classrooms', 'Sınıflarım', 'app_teacher_classrooms', $currentPath, '/ogretmen/siniflarim');
        }
        if ($this->holdsTeacherProfile($actor)) {
            $items[] = $this->item('teacher_profile', 'Mesleki profil', 'app_teacher_profile', $currentPath, '/ogretmen/profil');
        }

        if ($this->adminAuthorization->canViewCommerce($actor)) {
            $items[] = $this->item('packages', 'Paketler', 'app_admin_packages', $currentPath, '/yonetim/paketler', false, 'package');
            $items[] = $this->item('offers', 'Teklifler', 'app_admin_offers', $currentPath, '/yonetim/teklifler', false, 'package');
            $items[] = $this->item('orders', 'Siparişler', 'app_admin_orders', $currentPath, '/yonetim/siparisler', false, 'orders');
            $items[] = $this->item('subscriptions', 'Abonelikler', 'app_admin_subscriptions', $currentPath, '/yonetim/abonelikler', false, 'package');
            $items[] = $this->item('licenses', 'Lisanslar', 'app_admin_licenses', $currentPath, '/yonetim/lisanslar', false, 'package');
        }
        if ($isSa) {
            $items[] = $this->item('trial', 'Deneme üyeliği', 'app_admin_trial', $currentPath, '/yonetim/deneme-uyeligi', false, 'package');
            $items[] = $this->item('content_production', 'İçerik üretimi', 'app_admin_content_production', $currentPath, '/yonetim/icerik-uretimi', false, 'audit');
            $items[] = $this->item('payments', 'Ödemeler', 'app_admin_payments', $currentPath, '/yonetim/odemeler', false, 'payments');
            $items[] = $this->item('webhooks', 'Webhook', 'app_admin_webhooks', $currentPath, '/yonetim/webhook', false, 'webhooks');
            $items[] = $this->item('reconciliations', 'Uzlaştırma', 'app_admin_reconciliations', $currentPath, '/yonetim/uzlastirma', false, 'reconciliations');
        }
        if ($canAudit) {
            $items[] = $this->item('audit', 'Denetim kayıtları', 'app_admin_audit', $currentPath);
        }
        if ($isSa) {
            $items[] = $this->item('auth_methods', 'Giriş ve kayıt yöntemleri', 'app_admin_auth_methods', $currentPath, '/yonetim/giris-yontemleri', false, 'users');
            $items[] = $this->item('google_login', 'Google ile giriş', 'app_admin_google_login', $currentPath, '/yonetim/google-giris', false, 'users');
            $items[] = $this->item('microsoft_login', 'Hotmail/Outlook ile giriş', 'app_admin_microsoft_login', $currentPath, '/yonetim/microsoft-giris', false, 'users');
            $items[] = $this->item('data_imports', 'Veri aktarımları', 'app_admin_data_imports', $currentPath, '/yonetim/veri-aktarimlari', false, 'archive');
            $items[] = $this->item('privacy_requests', 'KVKK veri talepleri', 'app_admin_privacy_requests', $currentPath, '/yonetim/bolum/kvkk-talepleri', false, 'users');
            $items[] = $this->item('role_preview', 'Rol olarak gez', 'app_admin_role_preview', $currentPath, '/yonetim/rol-olarak-gez', false, 'users');
        }
        if ($this->adminAuthorization->canViewSystemSummary($actor)) {
            $items[] = $this->item('system', 'Sistem', 'app_admin_system', $currentPath);
        }
        if ($this->adminAuthorization->canManageSchoolList($actor)) {
            $items[] = $this->item('school_list', 'Okul listesi', 'app_admin_school_list', $currentPath, '/yonetim/okul-listesi', false, 'institutions');
        }
        if ($this->adminAuthorization->canManagePlatformSettings($actor)) {
            $items[] = $this->item('platform_settings', 'Platform ayarları', 'app_admin_platform_settings', $currentPath, '/yonetim/bolum/ayarlar', false, 'system');
        }
        if ($this->adminAuthorization->canViewPlannedAdminSections($actor)) {
            $items[] = $this->item('assignments', 'Ödev ve projeler', 'app_admin_homework_overview', $currentPath, '/yonetim/bolum/odevler', false, 'tests');
            $items[] = $this->item('reports', 'Raporlar', 'app_admin_reports_overview', $currentPath, null, false, 'tests');
            $items[] = $this->item('documents', 'Dokümanlar', 'app_admin_documents_inventory', $currentPath, null, false, 'media_pdf');
            $items[] = $this->item('videos', 'Videolar', 'app_admin_videos_inventory', $currentPath, null, false, 'media_play');
            $items[] = $this->item('video_catalog', 'Video kataloğu', 'app_admin_video_library', $currentPath, '/yonetim/bolum/video-katalog', false, 'media_play');
            $items[] = $this->item('storage', 'Depolama', 'app_admin_media_inventory', $currentPath, null, false, 'media_cloud');
            $items[] = $this->item('games', 'Oyunlar', 'app_admin_games', $currentPath, null, false, 'catalog');
            $items[] = $this->item('simulations', 'Simülasyonlar', 'app_admin_simulations', $currentPath, null, false, 'flask');
            $items[] = $this->item('qna', 'Gelen sorular', 'app_admin_qna', $currentPath, null, false, 'questions');
            if ($this->adminAuthorization->canManageQnaModeration($actor)) {
                $items[] = $this->item('qna_moderation', 'Moderasyon', 'app_admin_qna_moderation', $currentPath, '/yonetim/bolum/soru-cevap/moderasyon', false, 'filter');
            }
            if ($this->adminAuthorization->canManageQnaPublications($actor)) {
                $items[] = $this->item('qna_publications', 'Vitrin yayınları', 'app_admin_qna_publications', $currentPath, '/yonetim/bolum/soru-cevap/vitrin', false, 'globe');
            }
            if ($this->adminAuthorization->canManageQnaExpertAssignments($actor)) {
                $items[] = $this->item('qna_expert_assignments', 'Uzman atamaları', 'app_admin_qna_expert_assignments', $currentPath, '/yonetim/bolum/soru-cevap/uzman-atamalari', false, 'users');
            }
            // feedback: AdminFeedbackController alone uses ADMIN_SECTION_ENTRY; no matching
            // AdminAuthorization method exists — item intentionally omitted.
            $items[] = $this->item('home_sections', 'Ana sayfa bölümleri', 'app_admin_home_sections', $currentPath, '/yonetim/bolum/ana-sayfa', false, 'home');
            $items[] = $this->item('menu_footer', 'Menü ve footer', 'app_admin_menu_footer', $currentPath, '/yonetim/bolum/menu-footer', false, 'nodes');
            $items[] = $this->item('pages', 'Sayfalar', 'app_admin_pages', $currentPath, '/yonetim/bolum/sayfalar', false, 'media_page');
            $items[] = $this->item('faq', 'SSS', 'app_admin_faq', $currentPath, '/yonetim/bolum/sss', false, 'globe');
            $items[] = $this->item('site_cards', 'Footer ve kartlar', 'app_admin_site_cards', $currentPath, '/yonetim/bolum/site-kartlari', false, 'nodes');
            $items[] = $this->item('hero_slider', 'Hero / Vitrin', 'app_admin_hero_slider', $currentPath, '/yonetim/bolum/vitrin', false, 'media_play');
            $items[] = $this->item('seo', 'SEO', 'app_admin_seo', $currentPath, '/yonetim/bolum/seo', false, 'globe');
            $items[] = $this->item('notifications', 'Bildirimler', 'app_admin_notifications_overview', $currentPath, '/yonetim/bolum/bildirimler', false, 'bell');
            $items[] = $this->item('contact_support', 'İletişim ayarları', 'app_admin_contact_support', $currentPath, '/yonetim/bolum/iletisim', false, 'support');
        }
        if ($this->adminAuthorization->canAccessAdminShell($actor)) {
            $items[] = $this->item('document_queue', 'Doküman kuyruğu', 'app_admin_document_library', $currentPath, '/yonetim/bolum/dokuman-kuyrugu', false, 'media_pdf');
        }
        if ($this->adminAuthorization->canManageSupport($actor)) {
            $items[] = $this->item('support', 'Destek talepleri', 'app_admin_support', $currentPath, '/yonetim/bolum/destek', false, 'support');
        }
        if ($canTigi) {
            $items[] = $this->item('tigi', 'Tigi', 'app_admin_tigi', $currentPath, '/yonetim/tigi', false, 'support');
        }

        $items[] = $this->item('account', 'Hesabım', 'app_account', $currentPath);
        $items = $this->singleCurrent($items);

        return [
            'nav_items' => $items,
            'nav_sections' => $this->sections($items, $workspaceShell),
            'mobile_nav' => $workspaceShell ? $items : [],
            'panel_role_label' => $isSa ? 'Süper Yönetici' : ($canShell ? 'Yönetici' : WorkspaceRoleLabels::content($actor->getRoles())),
            'display_name' => trim($actor->getFirstName().' '.$actor->getLastName()),
            'greeting_name' => $this->greetingName->friendlyFirstName($actor->getFirstName()) ?? '',
            'avatar_initials' => $this->initials($actor),
            'workspace_shell' => $workspaceShell,
        ];
    }

    /**
     * @param list<array{id: string, label: string, href: string, current: bool, icon: string, stage: string, badge: int|null}> $items
     *
     * @return list<array{id: string, label: string, tone: string, open: bool, has_pending: bool, items: list<array{id: string, label: string, href: string, current: bool, icon: string, stage: string, badge: int|null}>}>
     */
    private function sections(array $items, bool $workspaceShell): array
    {
        $byId = [];
        foreach ($items as $item) {
            if (\in_array($item['id'], ['account', 'roadmap'], true)) {
                continue;
            }
            $byId[$item['id']] = $item;
        }

        if ($workspaceShell) {
            $groups = [
                ['id' => 'general', 'label' => 'Genel', 'tone' => 'panel', 'ids' => ['dashboard', 'system']],
                ['id' => 'management', 'label' => 'Yönetim', 'tone' => 'people', 'ids' => ['users', 'teacher_applications', 'institution_applications', 'institutions']],
                ['id' => 'education', 'label' => 'Eğitim', 'tone' => 'learn', 'ids' => ['catalog', 'curriculum', 'learning_contents', 'questions', 'tests', 'review_queue', 'qna', 'classrooms', 'teacher_profile', 'tigi']],
                ['id' => 'operations', 'label' => 'Operasyon', 'tone' => 'pay', 'ids' => ['payments', 'webhooks', 'reconciliations', 'audit']],
            ];

            return $this->buildSectionsFromGroups($groups, $byId, applyAdminLabels: false);
        }

        return $this->buildSectionsFromGroups(self::ADMIN_GROUPS, $byId, applyAdminLabels: true);
    }

    /**
     * @param list<array{id: string, label: string, tone: string, ids: list<string>}>                                                    $groups
     * @param array<string, array{id: string, label: string, href: string, current: bool, icon: string, stage: string, badge: int|null}> $byId
     *
     * @return list<array{id: string, label: string, tone: string, open: bool, has_pending: bool, items: list<array{id: string, label: string, href: string, current: bool, icon: string, stage: string, badge: int|null}>}>
     */
    private function buildSectionsFromGroups(array $groups, array $byId, bool $applyAdminLabels): array
    {
        $assigned = [];
        $sections = [];

        foreach ($groups as $group) {
            $grouped = [];
            foreach ($group['ids'] as $id) {
                if (!isset($byId[$id])) {
                    continue;
                }
                $item = $byId[$id];
                if (isset($assigned[$id])) {
                    continue;
                }
                if ($applyAdminLabels && isset(self::ADMIN_LABELS[$id])) {
                    $item['label'] = self::ADMIN_LABELS[$id];
                }
                $grouped[] = $item;
                $assigned[$id] = true;
            }

            if ([] === $grouped) {
                continue;
            }

            $open = false;
            $hasPending = false;
            foreach ($grouped as $item) {
                if ($item['current']) {
                    $open = true;
                }
                if (null !== $item['badge'] && $item['badge'] > 0) {
                    $hasPending = true;
                }
            }

            $sections[] = [
                'id' => $group['id'],
                'label' => $group['label'],
                'tone' => $group['tone'],
                'open' => $open,
                'has_pending' => $hasPending,
                'items' => $grouped,
            ];
        }

        return $sections;
    }

    /**
     * @return array{id: string, label: string, href: string, current: bool, icon: string, stage: string, badge: int|null}
     */
    private function item(string $id, string $label, string $route, string $currentPath, ?string $pathPrefix = null, bool $exact = false, ?string $icon = null, ?int $badge = null): array
    {
        $href = $this->urlGenerator->generate($route);
        $prefix = rtrim($pathPrefix ?? $href, '/');
        $current = $exact
            ? $currentPath === $href
            : ($currentPath === $prefix || str_starts_with($currentPath, $prefix.'/'));

        return [
            'id' => $id,
            'label' => $label,
            'href' => $href,
            'current' => $current,
            'icon' => $this->icons->resolve($icon ?? $id),
            'stage' => 'ready',
            'badge' => $badge,
        ];
    }

    /**
     * @param list<array{id: string, label: string, href: string, current: bool, icon: string, stage: string, badge: int|null}> $items
     *
     * @return list<array{id: string, label: string, href: string, current: bool, icon: string, stage: string, badge: int|null}>
     */
    private function singleCurrent(array $items): array
    {
        $winner = null;
        $winnerLength = -1;
        foreach ($items as $index => $item) {
            if (!$item['current']) {
                continue;
            }
            $length = \strlen($item['href']);
            if ($length > $winnerLength) {
                $winner = $index;
                $winnerLength = $length;
            }
        }
        if (null === $winner) {
            return $items;
        }
        foreach ($items as $index => $item) {
            $items[$index]['current'] = $index === $winner;
        }

        return $items;
    }

    private function holdsTeacherProfile(User $actor): bool
    {
        return \in_array(
            UserRole::Teacher->value,
            $this->roleHierarchy->getReachableRoleNames($actor->getRoles()),
            true,
        );
    }

    private function initials(User $actor): string
    {
        $first = mb_substr($actor->getFirstName(), 0, 1);
        $last = mb_substr($actor->getLastName(), 0, 1);
        $pair = mb_strtoupper($first.$last);

        return '' !== $pair ? $pair : 'YN';
    }
}
