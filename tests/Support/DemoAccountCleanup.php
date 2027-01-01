<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Enum\UserAccountOrigin;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * "Rol olarak gez" demo accounts persist between tests; release what they borrow from shared
 * fixtures (a school location, a subject) so other tests can purge their own rows.
 */
final class DemoAccountCleanup
{
    public static function release(Connection $connection): void
    {
        $ids = $connection->fetchFirstColumn('SELECT id FROM users WHERE account_origin = ?', [UserAccountOrigin::Demo->value]);
        if ([] === $ids) {
            return;
        }
        $connection->executeStatement('UPDATE student_profiles SET school_location_id = NULL WHERE user_id IN (?)', [$ids], [ArrayParameterType::BINARY]);
        $connection->executeStatement('DELETE FROM teacher_professional_profile_subjects WHERE teacher_professional_profile_id IN (SELECT id FROM teacher_professional_profiles WHERE user_id IN (?))', [$ids], [ArrayParameterType::BINARY]);
        $connection->executeStatement('DELETE FROM teacher_professional_profiles WHERE user_id IN (?)', [$ids], [ArrayParameterType::BINARY]);
        // Rol olarak gez › Kurum: the demo school and everything under it.
        $school = $connection->fetchOne("SELECT id FROM institutions WHERE slug = 'testlig-demo-okulu'");
        if (false !== $school) {
            foreach (['classroom_student_enrollments', 'classroom_teacher_assignments', 'classroom_courses', 'classrooms', 'academic_years', 'institution_memberships'] as $table) {
                if ($connection->createSchemaManager()->tablesExist([$table])) {
                    $connection->executeStatement('DELETE FROM '.$table.' WHERE institution_id = ?', [$school], [\Doctrine\DBAL\ParameterType::BINARY]);
                }
            }
            $connection->executeStatement('DELETE FROM institutions WHERE id = ?', [$school], [\Doctrine\DBAL\ParameterType::BINARY]);
        }
    }
}
