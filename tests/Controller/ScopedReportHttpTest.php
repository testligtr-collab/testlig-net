<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\Support\AssessmentScoringTestFixtures;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Uid\Uuid;

/**
 * Kurum and öğretmen başarı raporu: own institution / own classrooms only, Excel and print work,
 * a teacher sees one student's breakdown, foreign classrooms and students give 404, students get 403.
 */
final class ScopedReportHttpTest extends WebTestCase
{
    use AssessmentScoringTestFixtures;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->rebindDeliveryFixtures();
        $this->cleanupDeliveryFixtures();
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->rebindDeliveryFixtures();
        $this->cleanupDeliveryFixtures();
        parent::tearDown();
    }

    public function testInstitutionAndTeacherSeeOnlyTheirOwnResults(): void
    {
        [$attempt, $run, $fx] = $this->submitAndScoreClassroomAttempt('scr1');
        $this->releases()->release($this->reloadScoringRun($run->getId()), $this->reloadUser($fx['owner']->getId()), 'release_scr1');
        $ownerEmail = $fx['owner']->getEmail();
        $teacherEmail = $fx['teacher']->getEmail();
        $studentEmail = $fx['student']->getEmail();
        $studentId = $attempt->getUser()->getId()->toRfc4122();
        self::ensureKernelShutdown();

        $client = static::createClient();
        $client->loginUser($this->user($ownerEmail));
        $client->request('GET', '/kurum/raporlar/basari');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Başarı raporu');
        self::assertSelectorTextContains('[data-testid="nrep-students"]', '1');
        self::assertSelectorTextContains('body', 'Gizli', 'One student is below the privacy threshold.');
        $client->request('GET', '/kurum/raporlar/basari?sinif='.str_repeat('a', 20));
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/kurum/raporlar/basari?sube='.Uuid::v7()->toRfc4122());
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/kurum/raporlar/basari.xlsx');
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('PK', (string) $client->getInternalResponse()->getContent());
        $client->request('GET', '/kurum/raporlar/basari/yazdir');
        self::assertSelectorExists('[data-testid="nrep-print-table"]');

        $client->loginUser($this->user($teacherEmail));
        $client->request('GET', '/ogretmen/raporlar');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="ogrenci"] option[value="'.$studentId.'"]');
        $client->request('GET', '/ogretmen/raporlar?ogrenci='.$studentId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('[data-testid="nrep-percent"]', '—', 'One chosen student shows numbers.');
        $client->request('GET', '/ogretmen/raporlar?ogrenci='.Uuid::v7()->toRfc4122());
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/ogretmen/raporlar?sinif='.str_repeat('b', 20));
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/ogretmen/raporlar.xlsx?ogrenci='.$studentId);
        self::assertResponseIsSuccessful();

        $client->loginUser($this->user($studentEmail));
        $client->request('GET', '/ogretmen/raporlar');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/kurum/raporlar/basari');
        self::assertResponseStatusCodeSame(403);
    }

    private function user(string $email): User
    {
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $user = $users->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }
}
