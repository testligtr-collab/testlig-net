<?php

declare(strict_types=1);

namespace App\Service\Panel;

use App\Calendar\InstitutionCalendarManager;
use App\Entity\User;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\FeatureFlags;
use App\Security\AdminAuthorization;
use App\Service\Admin\ContentWorkspaceSummary;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Presentation-only navigation for the student, parent, teacher and institution shells.
 *
 * Links mirror the existing role routes; route access is still enforced by each controller.
 * The role id always comes from a layout template, never from request input. Icon ids are
 * fixed here and still pass through the allowlist in components/admin_icon.html.twig.
 */
final class PanelNavBuilder
{
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly RequestStack $requestStack,
        private readonly ?FeatureFlags $featureFlags = null,
        private readonly ?Security $security = null,
        private readonly ?AdminAuthorization $adminAuthorization = null,
        private readonly ?ContentWorkspaceSummary $workspaceSummary = null,
        private readonly ?InstitutionCalendarManager $calendar = null,
    ) {
    }

    /**
     * @param string|null $current item id chosen by the controller (institution pages pass `nav`); when null the current route decides
     *
     * @return array{
     *     role: string,
     *     label: string,
     *     mobile_label: string,
     *     role_label: string,
     *     drawer_id: string,
     *     sidebar_id: string,
     *     brand_href: string,
     *     notifications: bool,
     *     notifications_href: string,
     *     notifications_current: bool,
     *     search: bool,
     *     search_placeholder: string,
     *     account_href: string,
     *     items: list<array{id: string, label: string, href: string, current: bool, icon: string}>,
     *     groups: list<array{label: ?string, items: list<array{id: string, label: string, href: string, current: bool, icon: string}>}>,
     *     primary: list<array{id: string, label: string, href: string, current: bool, icon: string}>,
     *     more: list<array{id: string, label: string, href: string, current: bool, icon: string}>
     * }
     */
    public function build(string $role, ?string $current = null): array
    {
        $config = $this->roleConfig($role);
        $hidden = 'teacher' === $role ? $this->hiddenWorkspaceItems() : [];
        $route = (string) ($this->requestStack->getCurrentRequest()?->attributes->get('_route') ?? '');

        /** @var array<string, array{id: string, label: string, href: string, current: bool, icon: string}> $items */
        $items = [];
        foreach ($config['items'] as $spec) {
            if (\in_array($spec['id'], $hidden, true)) {
                continue;
            }
            if (
                \in_array($spec['id'], ['games', 'simulations'], true)
                && $this->featureFlags instanceof FeatureFlags
                && !$this->featureFlags->isEnabled(FeatureFlag::InteractiveCatalog)
            ) {
                continue;
            }
            $items[$spec['id']] = [
                'id' => $spec['id'],
                'label' => $spec['label'],
                'href' => $this->urlGenerator->generate($spec['route']),
                'current' => null !== $current ? $current === $spec['id'] : $this->matches($route, $spec),
                'icon' => $spec['icon'],
            ];
        }

        $groups = [];
        foreach ($config['groups'] as $group) {
            $groupItems = [];
            foreach ($group['items'] as $id) {
                if (isset($items[$id])) {
                    $groupItems[] = $items[$id];
                }
            }
            if ([] !== $groupItems) {
                $groups[] = [
                    'label' => $group['label'],
                    'items' => $groupItems,
                ];
            }
        }

        $primary = [];
        foreach ($config['primary'] as $id) {
            if (isset($items[$id])) {
                $primary[] = $items[$id];
            }
        }
        $more = array_values(array_filter(
            $items,
            static fn (array $item): bool => !\in_array($item['id'], $config['primary'], true),
        ));

        $notificationsCurrent = str_starts_with($route, 'app_notifications');

        return [
            'role' => $role,
            'label' => $config['label'],
            'mobile_label' => $config['mobile_label'],
            'role_label' => $config['role_label'],
            'drawer_id' => $config['drawer_id'],
            'sidebar_id' => $config['sidebar_id'],
            'brand_href' => $this->urlGenerator->generate($config['brand_route']),
            'notifications' => $config['notifications'],
            'notifications_href' => $this->urlGenerator->generate('app_notifications'),
            'notifications_current' => $notificationsCurrent,
            'search' => $config['search'],
            'search_placeholder' => $config['search_placeholder'],
            'account_href' => $this->urlGenerator->generate('app_account'),
            'items' => array_values($items),
            'groups' => $groups,
            'primary' => $primary,
            'more' => $more,
        ];
    }

    /**
     * @return array{
     *     label: string,
     *     mobile_label: string,
     *     role_label: string,
     *     drawer_id: string,
     *     sidebar_id: string,
     *     brand_route: string,
     *     notifications: bool,
     *     search: bool,
     *     search_placeholder: string,
     *     primary: list<string>,
     *     groups: list<array{label: ?string, items: list<string>}>,
     *     items: list<array{id: string, label: string, route: string, icon: string, routes?: list<string>, prefixes?: list<string>}>
     * }
     */
    private function roleConfig(string $role): array
    {
        return match ($role) {
            'student' => [
                'label' => 'Öğrenci menüsü',
                'mobile_label' => 'Mobil öğrenci menüsü',
                'role_label' => 'Öğrenci',
                'drawer_id' => 'student-mobile-nav',
                'sidebar_id' => 'student-sidebar',
                'brand_route' => 'app_student_dashboard',
                'notifications' => true,
                'search' => false,
                'search_placeholder' => '',
                'primary' => ['dashboard', 'courses', 'tests', 'homeworks'],
                'groups' => [
                    ['label' => null, 'items' => ['dashboard']],
                    ['label' => 'Öğren', 'items' => ['courses', 'library', 'teacher_posts', 'games', 'simulations', 'tests', 'homeworks', 'qna']],
                    ['label' => 'Tekrar', 'items' => ['mistakes', 'saved', 'gaps']],
                    ['label' => 'Gelişim', 'items' => ['report_card', 'achievements', 'history', 'calendar', 'attendance', 'notes', 'announcements', 'profile']],
                ],
                'items' => [
                    ['id' => 'dashboard', 'label' => 'Panelim', 'route' => 'app_student_dashboard', 'icon' => 'dashboard', 'routes' => ['app_student_dashboard']],
                    ['id' => 'courses', 'label' => 'Derslerim', 'route' => 'app_student_courses', 'icon' => 'catalog', 'routes' => ['app_student_courses', 'app_student_course_subject', 'app_student_course_unit', 'app_student_course_topic']],
                    ['id' => 'library', 'label' => 'Kütüphanem', 'route' => 'app_student_library', 'icon' => 'learning_contents', 'routes' => ['app_student_library']],
                    ['id' => 'games', 'label' => 'Oyunlar', 'route' => 'app_student_games', 'icon' => 'catalog', 'routes' => ['app_student_games']],
                    ['id' => 'simulations', 'label' => 'Simülasyonlar', 'route' => 'app_student_simulations', 'icon' => 'flask', 'routes' => ['app_student_simulations']],
                    ['id' => 'tests', 'label' => 'Testlerim', 'route' => 'app_student_tests', 'icon' => 'tests', 'routes' => ['app_student_tests', 'app_student_test_show', 'app_student_test_solve', 'app_student_test_result']],
                    ['id' => 'homeworks', 'label' => 'Ödevlerim', 'route' => 'app_student_homeworks', 'icon' => 'learning_contents', 'routes' => ['app_student_homeworks', 'app_student_homework_show', 'app_student_homework_draft', 'app_student_homework_submit']],
                    ['id' => 'qna', 'label' => 'Soru-Cevap', 'route' => 'app_student_qna_index', 'icon' => 'questions', 'routes' => ['app_student_qna_index', 'app_student_qna_new', 'app_student_qna_show']],
                    ['id' => 'report_card', 'label' => 'Karnem', 'route' => 'app_student_report_card', 'icon' => 'audit', 'routes' => ['app_student_report_card']],
                    ['id' => 'achievements', 'label' => 'Rozetlerim', 'route' => 'app_student_achievements', 'icon' => 'audit', 'routes' => ['app_student_achievements']],
                    ['id' => 'gaps', 'label' => 'Eksik konularım', 'route' => 'app_student_gaps', 'icon' => 'audit', 'routes' => ['app_student_gaps']],
                    ['id' => 'mistakes', 'label' => 'Yanlışlarım', 'route' => 'app_student_mistakes', 'icon' => 'questions', 'routes' => ['app_student_mistakes']],
                    ['id' => 'saved', 'label' => 'Kaydettiklerim', 'route' => 'app_student_saved_questions', 'icon' => 'questions', 'routes' => ['app_student_saved_questions']],
                    ['id' => 'notes', 'label' => 'Öğretmen notları', 'route' => 'app_student_notes', 'icon' => 'support', 'routes' => ['app_student_notes']],
                    ['id' => 'calendar', 'label' => 'Takvim', 'route' => 'app_student_calendar', 'icon' => 'calendar', 'routes' => ['app_student_calendar']],
                    ['id' => 'history', 'label' => 'Geçmişim', 'route' => 'app_student_test_history', 'icon' => 'clock', 'routes' => ['app_student_test_history']],
                    ['id' => 'attendance', 'label' => 'Devamsızlığım', 'route' => 'app_student_attendance', 'icon' => 'calendar', 'routes' => ['app_student_attendance']],
                    ['id' => 'announcements', 'label' => 'Duyurular', 'route' => 'app_student_announcements', 'icon' => 'bell', 'routes' => ['app_student_announcements']],
                    ['id' => 'notifications', 'label' => 'Bildirimler', 'route' => 'app_notifications', 'icon' => 'bell', 'prefixes' => ['app_notifications']],
                    ['id' => 'support', 'label' => 'Destek', 'route' => 'app_support_index', 'icon' => 'support', 'prefixes' => ['app_support', 'app_feedback']],
                    ['id' => 'profile', 'label' => 'Profil', 'route' => 'app_student_profile', 'icon' => 'users', 'routes' => ['app_student_profile', 'app_student_onboarding']],
                    ['id' => 'teacher_posts', 'label' => 'Öğretmeninden', 'route' => 'app_student_teacher_posts', 'icon' => 'learning_contents', 'routes' => ['app_student_teacher_posts']],
                ],
            ],
            'parent' => [
                'label' => 'Veli menüsü',
                'mobile_label' => 'Mobil veli menüsü',
                'role_label' => 'Veli',
                'drawer_id' => 'parent-mobile-nav',
                'sidebar_id' => 'parent-sidebar',
                'brand_route' => 'app_parent_dashboard',
                'notifications' => true,
                'search' => false,
                'search_placeholder' => '',
                'primary' => ['dashboard', 'children', 'tests', 'notifications'],
                'groups' => [
                    ['label' => null, 'items' => ['dashboard']],
                    ['label' => 'Çocuklarım', 'items' => ['children', 'tests']],
                    ['label' => 'Hesap', 'items' => ['notifications', 'support']],
                ],
                'items' => [
                    ['id' => 'dashboard', 'label' => 'Panelim', 'route' => 'app_parent_dashboard', 'icon' => 'dashboard', 'routes' => ['app_parent_dashboard']],
                    ['id' => 'children', 'label' => 'Çocuklarım', 'route' => 'app_parent_children', 'icon' => 'users', 'routes' => ['app_parent_children', 'app_parent_child', 'app_parent_child_gaps', 'app_parent_child_weekly', 'app_parent_child_report_card', 'app_parent_link']],
                    ['id' => 'tests', 'label' => 'Test sonuçları', 'route' => 'app_parent_tests', 'icon' => 'tests', 'routes' => ['app_parent_tests']],
                    ['id' => 'notifications', 'label' => 'Bildirimler', 'route' => 'app_notifications', 'icon' => 'bell', 'prefixes' => ['app_notifications']],
                    ['id' => 'support', 'label' => 'Destek', 'route' => 'app_support_index', 'icon' => 'support', 'prefixes' => ['app_support', 'app_feedback']],
                ],
            ],
            'teacher' => [
                'label' => 'Öğretmen menüsü',
                'mobile_label' => 'Mobil öğretmen menüsü',
                'role_label' => 'Öğretmen',
                'drawer_id' => 'teacher-mobile-nav',
                'sidebar_id' => 'teacher-sidebar',
                'brand_route' => 'app_workspace_dashboard',
                'notifications' => true,
                'search' => true,
                'search_placeholder' => 'İçerik, soru, test ara…',
                'primary' => ['dashboard', 'classrooms', 'homeworks', 'contents'],
                'groups' => [
                    ['label' => null, 'items' => ['dashboard']],
                    ['label' => 'Sınıf', 'items' => ['classrooms', 'reports', 'personal', 'homeworks', 'calendar']],
                    ['label' => 'Üretim', 'items' => ['contents', 'class_posts', 'documents', 'questions', 'pool_questions', 'tests', 'qna']],
                    ['label' => 'Etkinlikler', 'items' => ['games', 'simulations']],
                    ['label' => 'Yönetim', 'items' => ['review_queue', 'national_report', 'curriculum', 'tigi', 'support_desk']],
                    ['label' => 'Hesap', 'items' => ['profile', 'announcements', 'notifications', 'support']],
                ],
                'items' => [
                    ['id' => 'dashboard', 'label' => 'Panelim', 'route' => 'app_workspace_dashboard', 'icon' => 'dashboard', 'routes' => ['app_workspace_dashboard']],
                    ['id' => 'classrooms', 'label' => 'Sınıflarım', 'route' => 'app_teacher_classrooms', 'icon' => 'classrooms', 'prefixes' => ['app_teacher_classroom', 'app_teacher_test']],
                    ['id' => 'reports', 'label' => 'Başarı raporu', 'route' => 'app_teacher_achievement_report', 'icon' => 'nodes', 'prefixes' => ['app_teacher_achievement_report']],
                    ['id' => 'homeworks', 'label' => 'Ödevlerim', 'route' => 'app_teacher_homeworks', 'icon' => 'calendar', 'prefixes' => ['app_teacher_homework']],
                    ['id' => 'documents', 'label' => 'Dokümanlarım', 'route' => 'app_teacher_documents', 'icon' => 'learning_contents', 'prefixes' => ['app_teacher_document']],
                    ['id' => 'calendar', 'label' => 'Takvim', 'route' => 'app_teacher_calendar', 'icon' => 'calendar', 'routes' => ['app_teacher_calendar']],
                    ['id' => 'contents', 'label' => 'İçeriklerim', 'route' => 'app_admin_learning_contents', 'icon' => 'learning_contents', 'prefixes' => ['app_admin_learning_content']],
                    ['id' => 'personal', 'label' => 'Kişisel sınıflarım', 'route' => 'app_teacher_personal_workspace', 'icon' => 'classrooms', 'routes' => ['app_teacher_personal_workspace']],
                    ['id' => 'questions', 'label' => 'Soru bankası', 'route' => 'app_teacher_question_bank', 'icon' => 'questions', 'prefixes' => ['app_teacher_question_bank', 'app_admin_question']],
                    ['id' => 'pool_questions', 'label' => 'Soru havuzu', 'route' => 'app_admin_questions', 'icon' => 'questions', 'prefixes' => ['app_admin_question']],
                    ['id' => 'tests', 'label' => 'Testler', 'route' => 'app_teacher_tests', 'icon' => 'tests', 'prefixes' => ['app_teacher_tests', 'app_admin_test']],
                    ['id' => 'review_queue', 'label' => 'Onay kuyruğu', 'route' => 'app_admin_review_queue', 'icon' => 'audit', 'routes' => ['app_admin_review_queue']],
                    ['id' => 'qna', 'label' => 'Soru-Cevap', 'route' => 'app_workspace_qna_index', 'icon' => 'questions', 'prefixes' => ['app_workspace_qna']],
                    ['id' => 'national_report', 'label' => 'Türkiye geneli rapor', 'route' => 'app_workspace_national_report', 'icon' => 'globe', 'prefixes' => ['app_workspace_national_report']],
                    ['id' => 'curriculum', 'label' => 'Programlar', 'route' => 'app_admin_curriculum', 'icon' => 'catalog', 'prefixes' => ['app_admin_curriculum']],
                    ['id' => 'tigi', 'label' => 'Tigi', 'route' => 'app_admin_tigi', 'icon' => 'support', 'prefixes' => ['app_admin_tigi']],
                    ['id' => 'support_desk', 'label' => 'Destek talepleri', 'route' => 'app_admin_support', 'icon' => 'support', 'prefixes' => ['app_admin_support']],
                    ['id' => 'profile', 'label' => 'Mesleki profil', 'route' => 'app_teacher_profile', 'icon' => 'users', 'routes' => ['app_teacher_profile']],
                    ['id' => 'announcements', 'label' => 'Duyurular', 'route' => 'app_teacher_announcements', 'icon' => 'bell', 'routes' => ['app_teacher_announcements']],
                    ['id' => 'notifications', 'label' => 'Bildirimler', 'route' => 'app_notifications', 'icon' => 'bell', 'prefixes' => ['app_notifications']],
                    ['id' => 'support', 'label' => 'Destek', 'route' => 'app_support_index', 'icon' => 'support', 'prefixes' => ['app_support', 'app_feedback']],
                    ['id' => 'games', 'label' => 'Oyunlar', 'route' => 'app_teacher_games', 'icon' => 'catalog', 'routes' => ['app_teacher_games']],
                    ['id' => 'simulations', 'label' => 'Simülasyonlar', 'route' => 'app_teacher_simulations', 'icon' => 'flask', 'routes' => ['app_teacher_simulations']],
                    ['id' => 'class_posts', 'label' => 'Sınıfım için içerik', 'route' => 'app_teacher_class_posts', 'icon' => 'learning_contents', 'routes' => ['app_teacher_class_posts']],
                ],
            ],
            'institution' => [
                'label' => 'Kurum menüsü',
                'mobile_label' => 'Mobil kurum menüsü',
                'role_label' => 'Kurum',
                'drawer_id' => 'institution-mobile-nav',
                'sidebar_id' => 'institution-sidebar',
                'brand_route' => 'app_institution_overview',
                'notifications' => true,
                'search' => true,
                'search_placeholder' => 'Öğrenci, öğretmen, sınıf ara…',
                'primary' => ['overview', 'teachers', 'students', 'classrooms'],
                'groups' => [
                    ['label' => null, 'items' => ['overview']],
                    ['label' => 'Okul', 'items' => ['classrooms', 'teachers', 'students', 'years', 'announcements', 'calendar']],
                    ['label' => 'Ölçme', 'items' => ['question_bank', 'tests', 'achievement_report', 'mastery_report']],
                    ['label' => 'Etkinlikler', 'items' => ['games', 'simulations']],
                    ['label' => 'Hesap', 'items' => ['notifications', 'support']],
                ],
                'items' => [
                    ['id' => 'overview', 'label' => 'Genel bakış', 'route' => 'app_institution_overview', 'icon' => 'dashboard'],
                    ['id' => 'classrooms', 'label' => 'Sınıflar', 'route' => 'app_institution_classrooms', 'icon' => 'classrooms'],
                    ['id' => 'teachers', 'label' => 'Öğretmenler', 'route' => 'app_institution_teachers', 'icon' => 'users'],
                    ['id' => 'students', 'label' => 'Öğrenciler', 'route' => 'app_institution_students', 'icon' => 'users'],
                    ['id' => 'years', 'label' => 'Eğitim dönemleri', 'route' => 'app_institution_academic_years', 'icon' => 'calendar'],
                    ['id' => 'announcements', 'label' => 'Duyurular', 'route' => 'app_institution_announcements', 'icon' => 'bell', 'routes' => ['app_institution_announcements']],
                    ['id' => 'calendar', 'label' => 'Takvim', 'route' => 'app_institution_calendar', 'icon' => 'calendar', 'routes' => ['app_institution_calendar']],
                    ['id' => 'question_bank', 'label' => 'Soru bankası', 'route' => 'app_institution_question_bank', 'icon' => 'questions', 'routes' => ['app_institution_question_bank', 'app_institution_question_new', 'app_institution_question_show']],
                    ['id' => 'tests', 'label' => 'Testler', 'route' => 'app_institution_tests', 'icon' => 'tests'],
                    ['id' => 'achievement_report', 'label' => 'Başarı raporu', 'route' => 'app_institution_achievement_report', 'icon' => 'nodes', 'prefixes' => ['app_institution_achievement_report']],
                    ['id' => 'mastery_report', 'label' => 'Kazanım raporu', 'route' => 'app_institution_mastery_report', 'icon' => 'audit', 'routes' => ['app_institution_mastery_report']],
                    ['id' => 'notifications', 'label' => 'Bildirimler', 'route' => 'app_notifications', 'icon' => 'bell', 'prefixes' => ['app_notifications']],
                    ['id' => 'support', 'label' => 'Destek', 'route' => 'app_support_index', 'icon' => 'support', 'prefixes' => ['app_support', 'app_feedback']],
                    ['id' => 'games', 'label' => 'Oyunlar', 'route' => 'app_institution_games', 'icon' => 'catalog', 'routes' => ['app_institution_games']],
                    ['id' => 'simulations', 'label' => 'Simülasyonlar', 'route' => 'app_institution_simulations', 'icon' => 'flask', 'routes' => ['app_institution_simulations']],
                ],
            ],
            default => throw new \InvalidArgumentException(\sprintf('Unknown panel role "%s".', $role)),
        };
    }

    /**
     * Workspace (teacher shell) items the signed-in account cannot open.
     *
     * Presentation only: each controller still enforces its own access rule. Teacher-only
     * pages are hidden from moderators, the expert Q&A queue from non-experts, and the
     * platform modules (programs, Tigi, support desk) from accounts without that grant.
     *
     * @return list<string>
     */
    private function hiddenWorkspaceItems(): array
    {
        $user = $this->security?->getUser();
        if (!$user instanceof User || !$this->adminAuthorization instanceof AdminAuthorization) {
            return ['national_report', 'curriculum', 'tigi', 'support_desk', 'review_queue', 'pool_questions'];
        }
        $hidden = [];
        $classrooms = $this->workspaceSummary instanceof ContentWorkspaceSummary ? $this->workspaceSummary->activeClassroomCount($user) : null;
        $calendar = $this->calendar instanceof InstitutionCalendarManager ? $this->calendar->teacherMayRead($user) : null;
        // A teacher may hold only an institution membership (no global role), so classes and
        // memberships count as teaching too.
        $teaches = $this->security->isGranted('ROLE_TEACHER') || ($classrooms ?? 0) > 0 || true === $calendar;
        if (!$teaches) {
            // Öğretmen olmayan (moderatör vb.) öğretmen soru bankası yerine platform soru havuzunu görür.
            array_push($hidden, 'classrooms', 'reports', 'personal', 'homeworks', 'documents', 'calendar', 'profile', 'announcements', 'questions', 'class_posts');
            if (!$this->adminAuthorization->canViewQuestionBank($user)) {
                $hidden[] = 'pool_questions';
            }
        } else {
            $hidden[] = 'pool_questions';
            if (0 === $classrooms) {
                array_push($hidden, 'classrooms', 'reports', 'homeworks');
            }
            if (false === $calendar) {
                $hidden[] = 'calendar';
            }
        }
        if (!$this->adminAuthorization->canAccessExpertQnaQueue($user)) {
            $hidden[] = 'qna';
        }
        if (!$this->adminAuthorization->canViewLearningContentWorkspace($user)) {
            $hidden[] = 'contents';
        }
        // Öğretmen kendi testlerini kişisel alanında hazırlar; havuz yetkisi yoksa da menüde kalır.
        if (!$teaches && !$this->adminAuthorization->canViewTestBank($user)) {
            $hidden[] = 'tests';
        }
        if (!$this->adminAuthorization->canViewCurriculum($user)) {
            $hidden[] = 'curriculum';
        }
        // Raporlar bölümü Rol bölümlerinden kapatılabilir; Süper Yönetici/Yönetici yönetim kabuğunu kullanır.
        if ((!$this->security->isGranted('ROLE_MODERATOR') && !$this->security->isGranted('ROLE_HEAD_TEACHER') && !$this->security->isGranted('ROLE_EXPERT_TEACHER'))
            || !$this->adminAuthorization->canViewStaffReports($user)) {
            $hidden[] = 'national_report';
        }
        if (!$this->adminAuthorization->canViewReviewQueue($user)) {
            $hidden[] = 'review_queue';
        }
        if (!$this->adminAuthorization->canManageTigi($user)) {
            $hidden[] = 'tigi';
        }
        if (!$this->adminAuthorization->canManageSupport($user)) {
            $hidden[] = 'support_desk';
        }

        return $hidden;
    }

    /**
     * @param array{id: string, label: string, route: string, icon: string, routes?: list<string>, prefixes?: list<string>} $spec
     */
    private function matches(string $route, array $spec): bool
    {
        if ('' === $route) {
            return false;
        }
        if (\in_array($route, $spec['routes'] ?? [], true)) {
            return true;
        }
        foreach ($spec['prefixes'] ?? [] as $prefix) {
            if (str_starts_with($route, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
