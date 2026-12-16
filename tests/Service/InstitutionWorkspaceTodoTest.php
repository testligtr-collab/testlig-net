<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Enum\InstitutionMembershipRole;
use App\Enum\TeacherAssignmentRole;
use App\Service\InstitutionTeacherInvitationManager;
use App\Service\InstitutionWorkspaceQuery;
use App\Tests\Support\AssessmentDeliveryTestFixtures;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "Yapılacaklar" on /kurum: teacherless active classrooms and usable teacher invitations of the
 * selected institution only.
 */
final class InstitutionWorkspaceTodoTest extends KernelTestCase
{
    use AssessmentDeliveryTestFixtures;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->rebindDeliveryFixtures();
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        if (isset($this->em)) {
            if (!$this->em->isOpen()) {
                $this->resetDoctrineDelivery();
            }
            $this->cleanup();
        }
        parent::tearDown();
    }

    public function testCountsStayInsideTheInstitution(): void
    {
        [$owner, , $institution, , $classroom] = $this->readyClassroom('iwt-a');
        [, , $other] = $this->readyClassroom('iwt-b');
        $query = $this->query();

        self::assertSame([1, 0], $this->counts($query, $institution));
        self::assertSame([1, 0], $this->counts($query, $other));

        $teacher = $this->activeUser('iwt-a-teacher@example.com');
        $membership = $this->membershipManager()->addMember($institution, $owner, $teacher, InstitutionMembershipRole::Teacher, 'add_teacher');
        $this->teacherManager()->assign($classroom, $owner, $membership, TeacherAssignmentRole::HomeroomTeacher, 'assign_teacher');
        self::assertSame([0, 0], $this->counts($query, $institution));
        self::assertSame([1, 0], $this->counts($query, $other), 'another institution keeps its own teacherless classroom');
        self::assertTrue($query->todo($institution)->isEmpty());

        $invites = static::getContainer()->get(InstitutionTeacherInvitationManager::class);
        self::assertInstanceOf(InstitutionTeacherInvitationManager::class, $invites);
        $invites->issue($owner, $institution, 'iwt-a-invitee1@example.com', '');
        $invites->issue($owner, $institution, 'iwt-a-invitee2@example.com', '');
        self::assertSame([0, 2], $this->counts($query, $institution));
        self::assertSame([1, 0], $this->counts($query, $other));

        $connection = $this->em->getConnection();
        $connection->executeStatement(
            "UPDATE institution_teacher_invitations SET expires_at = '2001-01-01 00:00:00' WHERE normalized_email = 'iwt-a-invitee1@example.com'",
        );
        $connection->executeStatement(
            "UPDATE institution_teacher_invitations SET revoked_at = '2001-01-01 00:00:00' WHERE normalized_email = 'iwt-a-invitee2@example.com'",
        );
        self::assertSame([0, 0], $this->counts($query, $institution), 'expired and revoked invitations are not pending');
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function counts(InstitutionWorkspaceQuery $query, \App\Entity\Institution $institution): array
    {
        $todo = $query->todo($institution);

        return [$todo->classroomsWithoutTeacher, $todo->pendingTeacherInvites];
    }

    private function query(): InstitutionWorkspaceQuery
    {
        $query = static::getContainer()->get(InstitutionWorkspaceQuery::class);
        self::assertInstanceOf(InstitutionWorkspaceQuery::class, $query);

        return $query;
    }

    private function cleanup(): void
    {
        $connection = $this->em->getConnection();
        if ($connection->createSchemaManager()->tablesExist(['institution_teacher_invitations'])) {
            $connection->executeStatement('DELETE FROM institution_teacher_invitations');
        }
        $this->cleanupDeliveryFixtures();
    }
}
