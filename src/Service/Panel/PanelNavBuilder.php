<?php

declare(strict_types=1);

namespace App\Service\Panel;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Presentation-only navigation for the student, parent, teacher and institution shells.
 *
 * Links mirror the existing role headers; route access is still enforced by each controller.
 * The role id always comes from a layout template, never from request input. Icon ids are
 * fixed here and still pass through the allowlist in components/admin_icon.html.twig.
 */
final class PanelNavBuilder
{
    /**
     * @var array<string, array{
     *     label: string,
     *     mobile_label: string,
     *     role_label: string,
     *     drawer_id: string,
     *     sidebar_id: string,
     *     brand_route: string,
     *     notifications: bool,
     *     primary: list<string>,
     *     items: list<array{id: string, label: string, route: string, icon: string, routes?: list<string>, prefixes?: list<string>}>
     * }>
     */
    private const ROLES = [
        'student' => [
            'label' => 'Öğrenci menüsü',
            'mobile_label' => 'Mobil öğrenci menüsü',
            'role_label' => 'Öğrenci',
            'drawer_id' => 'student-mobile-nav',
            'sidebar_id' => 'student-sidebar',
            'brand_route' => 'app_student_dashboard',
            'notifications' => true,
            'primary' => ['dashboard', 'courses', 'tests', 'homeworks', 'qna'],
            'items' => [
                ['id' => 'dashboard', 'label' => 'Panel', 'route' => 'app_student_dashboard', 'icon' => 'dashboard', 'routes' => ['app_student_dashboard']],
                ['id' => 'courses', 'label' => 'Dersler', 'route' => 'app_student_courses', 'icon' => 'catalog', 'routes' => ['app_student_courses', 'app_student_course_subject', 'app_student_course_unit', 'app_student_course_topic']],
                ['id' => 'tests', 'label' => 'Testler', 'route' => 'app_student_tests', 'icon' => 'tests', 'routes' => ['app_student_tests', 'app_student_test_show', 'app_student_test_solve', 'app_student_test_result']],
                ['id' => 'homeworks', 'label' => 'Ödevlerim', 'route' => 'app_student_homeworks', 'icon' => 'learning_contents', 'routes' => ['app_student_homeworks', 'app_student_homework_show', 'app_student_homework_draft', 'app_student_homework_submit']],
                ['id' => 'qna', 'label' => 'Soru-Cevap', 'route' => 'app_student_qna_index', 'icon' => 'questions', 'routes' => ['app_student_qna_index', 'app_student_qna_new', 'app_student_qna_show']],
                ['id' => 'history', 'label' => 'Geçmişim', 'route' => 'app_student_test_history', 'icon' => 'clock', 'routes' => ['app_student_test_history']],
                ['id' => 'profile', 'label' => 'Profil', 'route' => 'app_student_profile', 'icon' => 'users', 'routes' => ['app_student_profile', 'app_student_onboarding']],
                ['id' => 'account', 'label' => 'Hesabım', 'route' => 'app_account', 'icon' => 'account', 'routes' => ['app_account', 'app_account_change_password']],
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
            'primary' => ['dashboard', 'tests', 'children', 'account'],
            'items' => [
                ['id' => 'dashboard', 'label' => 'Panel', 'route' => 'app_parent_dashboard', 'icon' => 'dashboard', 'routes' => ['app_parent_dashboard']],
                ['id' => 'children', 'label' => 'Çocuklarım', 'route' => 'app_parent_children', 'icon' => 'users', 'routes' => ['app_parent_children', 'app_parent_child']],
                ['id' => 'tests', 'label' => 'Test sonuçları', 'route' => 'app_parent_tests', 'icon' => 'tests', 'routes' => ['app_parent_tests']],
                ['id' => 'account', 'label' => 'Hesabım', 'route' => 'app_account', 'icon' => 'account', 'routes' => ['app_account', 'app_account_change_password']],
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
            'primary' => ['workspace', 'classrooms', 'homeworks', 'contents', 'questions'],
            'items' => [
                ['id' => 'workspace', 'label' => 'Çalışma alanı', 'route' => 'app_workspace_dashboard', 'icon' => 'dashboard', 'routes' => ['app_workspace_dashboard']],
                ['id' => 'contents', 'label' => 'İçerikler', 'route' => 'app_admin_learning_contents', 'icon' => 'learning_contents', 'prefixes' => ['app_admin_learning_content']],
                ['id' => 'questions', 'label' => 'Sorular', 'route' => 'app_admin_questions', 'icon' => 'questions', 'prefixes' => ['app_admin_question']],
                ['id' => 'tests', 'label' => 'Testler', 'route' => 'app_admin_tests', 'icon' => 'tests', 'prefixes' => ['app_admin_test']],
                ['id' => 'classrooms', 'label' => 'Sınıflarım', 'route' => 'app_teacher_classrooms', 'icon' => 'classrooms', 'prefixes' => ['app_teacher_classroom', 'app_teacher_test']],
                ['id' => 'homeworks', 'label' => 'Ödevlerim', 'route' => 'app_teacher_homeworks', 'icon' => 'calendar', 'prefixes' => ['app_teacher_homework']],
                ['id' => 'profile', 'label' => 'Mesleki profil', 'route' => 'app_teacher_profile', 'icon' => 'users', 'routes' => ['app_teacher_profile']],
                ['id' => 'account', 'label' => 'Hesabım', 'route' => 'app_account', 'icon' => 'account', 'routes' => ['app_account', 'app_account_change_password']],
                ['id' => 'home', 'label' => 'Ana sayfa', 'route' => 'app_home', 'icon' => 'globe'],
            ],
        ],
        'institution' => [
            'label' => 'Kurum menüsü',
            'mobile_label' => 'Mobil kurum menüsü',
            'role_label' => 'Kurum',
            'drawer_id' => 'institution-mobile-nav',
            'sidebar_id' => 'institution-sidebar',
            'brand_route' => 'app_institution_overview',
            'notifications' => false,
            'primary' => ['overview', 'teachers', 'students', 'classrooms', 'tests'],
            'items' => [
                ['id' => 'overview', 'label' => 'Genel bakış', 'route' => 'app_institution_overview', 'icon' => 'dashboard'],
                ['id' => 'classrooms', 'label' => 'Sınıflar', 'route' => 'app_institution_classrooms', 'icon' => 'classrooms'],
                ['id' => 'teachers', 'label' => 'Öğretmenler', 'route' => 'app_institution_teachers', 'icon' => 'users'],
                ['id' => 'students', 'label' => 'Öğrenciler', 'route' => 'app_institution_students', 'icon' => 'users'],
                ['id' => 'tests', 'label' => 'Testler', 'route' => 'app_institution_tests', 'icon' => 'tests'],
                ['id' => 'account', 'label' => 'Hesabım', 'route' => 'app_account', 'icon' => 'account'],
                ['id' => 'home', 'label' => 'Ana sayfa', 'route' => 'app_home', 'icon' => 'globe'],
            ],
        ],
    ];

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly RequestStack $requestStack,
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
     *     items: list<array{id: string, label: string, href: string, current: bool, icon: string}>,
     *     primary: list<array{id: string, label: string, href: string, current: bool, icon: string}>,
     *     more: list<array{id: string, label: string, href: string, current: bool, icon: string}>
     * }
     */
    public function build(string $role, ?string $current = null): array
    {
        if (!isset(self::ROLES[$role])) {
            throw new \InvalidArgumentException(\sprintf('Unknown panel role "%s".', $role));
        }
        $config = self::ROLES[$role];
        $route = (string) ($this->requestStack->getCurrentRequest()?->attributes->get('_route') ?? '');

        /** @var array<string, array{id: string, label: string, href: string, current: bool, icon: string}> $items */
        $items = [];
        foreach ($config['items'] as $spec) {
            $items[$spec['id']] = [
                'id' => $spec['id'],
                'label' => $spec['label'],
                'href' => $this->urlGenerator->generate($spec['route']),
                'current' => null !== $current ? $current === $spec['id'] : $this->matches($route, $spec),
                'icon' => $spec['icon'],
            ];
        }

        $primary = [];
        foreach ($config['primary'] as $id) {
            if (isset($items[$id])) {
                $primary[] = $items[$id];
            }
        }
        $more = array_values(array_filter($items, static fn (array $item): bool => !\in_array($item['id'], $config['primary'], true)));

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
            'notifications_current' => str_starts_with($route, 'app_notifications'),
            'items' => array_values($items),
            'primary' => $primary,
            'more' => $more,
        ];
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
