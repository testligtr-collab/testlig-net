<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Enum\UserRole;
use App\Tests\Support\CommerceScenario;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Moderatör, Başöğretmen, Uzman öğretmen: Türkiye geneli rapor il/ilçe düzeyinde; okul süzgeci yok.
 */
final class WorkspaceNationalReportTest extends WebTestCase
{
    public function testPlatformRolesSeeDistrictLevelOnly(): void
    {
        $client = static::createClient();
        foreach ([UserRole::Moderator, UserRole::HeadTeacher, UserRole::ExpertTeacher] as $role) {
            $client->loginUser($this->withTeacherProfile($this->scenario()->activeUser('wnr_'.strtolower($role->name).'_'.bin2hex(random_bytes(3)).'@example.com', $role)));
            $client->request('GET', '/calisma-alani/raporlar');
            self::assertResponseIsSuccessful($role->name);
            self::assertSelectorExists('select[name="il"]');
            self::assertSelectorExists('select[name="ilce"]');
            self::assertSelectorNotExists('select[name="okul"]');
            self::assertSelectorTextContains('body', 'Okul adları ve okul sıralaması bu rolde gösterilmez.');
            $client->request('GET', '/calisma-alani/raporlar.xlsx');
            self::assertResponseIsSuccessful();
            $client->request('GET', '/calisma-alani/raporlar/yazdir');
            self::assertSelectorExists('[data-testid="nrep-print-table"]');
        }
    }

    public function testModeratorMenuHasReviewQueueAndPlatformPool(): void
    {
        $client = static::createClient();
        $client->loginUser($this->scenario()->activeUser('wnr_modnav_'.bin2hex(random_bytes(3)).'@example.com', UserRole::Moderator));
        $client->request('GET', '/calisma-alani');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a.pui-nav__link[href="/yonetim/inceleme-kuyrugu"]');
        self::assertSelectorExists('a.pui-nav__link[href="/yonetim/sorular"]');
        self::assertSelectorNotExists('a.pui-nav__link[href="/ogretmen/soru-bankasi"]');

        $client->loginUser($this->withTeacherProfile($this->scenario()->activeUser('wnr_tchnav_'.bin2hex(random_bytes(3)).'@example.com', UserRole::Teacher)));
        $client->request('GET', '/calisma-alani');
        self::assertSelectorNotExists('a.pui-nav__link[href="/yonetim/inceleme-kuyrugu"]');
        self::assertSelectorExists('a.pui-nav__link[href="/ogretmen/soru-bankasi"]');
    }

    public function testTeacherAndStudentCannotOpen(): void
    {
        $client = static::createClient();
        foreach ([UserRole::Teacher, UserRole::Student, UserRole::Parent] as $role) {
            $user = $this->scenario()->activeUser('wnr_no_'.strtolower($role->name).'_'.bin2hex(random_bytes(3)).'@example.com', $role);
            $client->loginUser(UserRole::Teacher === $role ? $this->withTeacherProfile($user) : $user);
            $client->request('GET', '/calisma-alani/raporlar');
            self::assertResponseStatusCodeSame(403);
        }
    }

    /** Teacher-type roles must finish the professional profile first (/ogretmen/profil) when a school list exists. */
    private function withTeacherProfile(\App\Entity\User $user): \App\Entity\User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        \App\Tests\Support\SchoolListFixtures::completeTeacher($em, $user);

        return $user;
    }

    private function scenario(): CommerceScenario
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return new CommerceScenario(static::getContainer(), $em);
    }
}
