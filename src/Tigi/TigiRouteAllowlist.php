<?php

declare(strict_types=1);

namespace App\Tigi;

use Symfony\Component\Routing\RouterInterface;

/**
 * Named routes a Tigi answer button may target. Free URLs are rejected.
 */
final class TigiRouteAllowlist
{
    /** @var list<string> */
    public const ROUTES = [
        'app_account',
        'app_account_change_password',
        'app_admin_academic_years',
        'app_admin_audit',
        'app_admin_branches',
        'app_admin_catalog',
        'app_admin_classrooms',
        'app_admin_curriculum',
        'app_admin_dashboard',
        'app_admin_institution_applications',
        'app_admin_institutions',
        'app_admin_learning_content_new',
        'app_admin_learning_contents',
        'app_admin_licenses',
        'app_admin_module_permissions',
        'app_admin_orders',
        'app_admin_packages',
        'app_admin_question_import',
        'app_admin_question_import_template',
        'app_admin_question_new',
        'app_admin_questions',
        'app_admin_teacher_applications',
        'app_admin_test_new',
        'app_admin_tests',
        'app_blog_index',
        'app_contact',
        'app_feedback_new',
        'app_forgot_password_request',
        'app_institution_academic_years',
        'app_institution_classroom_new',
        'app_institution_classrooms',
        'app_institution_overview',
        'app_institution_students',
        'app_institution_teacher_invite',
        'app_institution_teachers',
        'app_institution_test_new',
        'app_institution_tests',
        'app_institution_application',
        'app_legal_children',
        'app_legal_cookies',
        'app_legal_privacy',
        'app_legal_terms',
        'app_login',
        'app_news_index',
        'app_notifications',
        'app_parent_children',
        'app_parent_dashboard',
        'app_parent_link',
        'app_parent_tests',
        'app_public_catalog',
        'app_public_games',
        'app_public_qna_index',
        'app_public_simulations',
        'app_register',
        'app_resend_verification',
        'app_student_courses',
        'app_student_dashboard',
        'app_student_games',
        'app_student_homeworks',
        'app_student_profile',
        'app_student_qna_index',
        'app_student_simulations',
        'app_student_test_history',
        'app_student_tests',
        'app_support_index',
        'app_support_new',
        'app_teacher_application',
        'app_teacher_classrooms',
        'app_teacher_homework_new',
        'app_teacher_homeworks',
        'app_teacher_profile',
        'app_workspace_dashboard',
        'app_workspace_qna_index',
    ];

    public function __construct(
        private readonly RouterInterface $router,
    ) {
    }

    public function allows(string $route): bool
    {
        return \in_array($route, self::ROUTES, true) && null !== $this->router->getRouteCollection()->get($route);
    }

    /**
     * @return list<string>
     */
    public function missingFromRouter(): array
    {
        $missing = [];
        foreach (self::ROUTES as $route) {
            if (null === $this->router->getRouteCollection()->get($route)) {
                $missing[] = $route;
            }
        }

        return $missing;
    }
}
