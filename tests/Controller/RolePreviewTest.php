<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\StudentProfile;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\UserRole;
use App\RolePreview\RolePreviewRole;
use App\Tests\Support\CommerceScenario;
use App\Tests\Support\DemoAccountCleanup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Rol olarak gez": Super Admin only, demo accounts only, read only, audited.
 */
final class RolePreviewTest extends WebTestCase
{
    protected function tearDown(): void
    {
        if (static::$booted) {
            DemoAccountCleanup::release($this->em()->getConnection());
            $this->em()->getConnection()->executeStatement("DELETE FROM subjects WHERE code = 'rpv_fixture'");
        }
        parent::tearDown();
    }

    public function testSuperAdminBrowsesAsStudentReadOnlyAndReturns(): void
    {
        $client = static::createClient();
        $sa = $this->scenario()->superAdmin('rpv_sa_'.bin2hex(random_bytes(3)).'@example.com');
        $client->loginUser($sa);

        $crawler = $client->request('GET', '/yonetim/rol-olarak-gez');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Rol olarak gez');
        self::assertCount(\count(RolePreviewRole::cases()), $crawler->filter('[data-testid="role-preview-cards"] > li'));

        $form = $crawler->filter('form[action="/yonetim/rol-olarak-gez/ogrenci"]')->form(['sinif' => '7']);
        $client->submit($form);
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertStringContainsString('_rol_onizleme=', $location);

        $client->followRedirects();
        $client->request('GET', $location);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="role-preview-bar"]');
        self::assertSelectorTextContains('[data-testid="role-preview-bar"]', '7. sınıf öğrencisi');

        $demo = $this->user(RolePreviewRole::Student->email());
        self::assertTrue($demo->isDemo());
        self::assertSame('!', $demo->getPassword(), 'Demo accounts cannot sign in with a password.');

        // Read only: a write while previewing is refused and changes nothing.
        $client->followRedirects(false);
        $client->request('POST', '/ogrenci/profil', ['anything' => '1'], [], ['HTTP_REFERER' => 'http://localhost/ogrenci']);
        self::assertSame(303, $client->getResponse()->getStatusCode());
        self::assertSame(7, $this->grade($demo));

        // The grade switch in the bar is the one allowed write.
        $client->request('GET', '/ogrenci');
        $bar = $client->getCrawler()->filter('form[action="/hesabim/rol-onizleme/sinif"]')->form(['sinif' => '3']);
        $client->submit($bar);
        self::assertSame(3, $this->grade($demo));

        // Back to the admin panel as Super Admin.
        $client->request('GET', '/yonetim/rol-olarak-gez?_rol_onizleme=_exit');
        $client->followRedirects();
        $client->request('GET', '/yonetim/rol-olarak-gez');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="role-preview-bar"]');

        $actions = $this->em()->getConnection()->fetchFirstColumn(
            'SELECT action FROM security_audit_events WHERE actor_user_id = :id',
            ['id' => $sa->getId()->toBinary()],
        );
        self::assertContains(SecurityAuditAction::RolePreviewStarted->value, $actions);
        self::assertContains(SecurityAuditAction::RolePreviewEnded->value, $actions);
    }

    public function testEveryRoleOpensItsPanel(): void
    {
        $client = static::createClient();
        // Demo öğretmen profili bir branş ister; boş test veritabanında bir branş hazırla.
        if (null === $this->em()->getRepository(\App\Entity\Subject::class)->findOneBy([])) {
            $this->em()->persist(\App\Entity\Subject::create('rpv_fixture', 'Matematik', 'matematik', 'rpv-fixture', new \DateTimeImmutable()));
            $this->em()->flush();
        }
        foreach (RolePreviewRole::cases() as $role) {
            $client->loginUser($this->scenario()->superAdmin('rpv_all_'.$role->value.bin2hex(random_bytes(3)).'@example.com'));
            $crawler = $client->request('GET', '/yonetim/rol-olarak-gez');
            $client->submit($crawler->filter('form[action="/yonetim/rol-olarak-gez/'.$role->value.'"]')->form());
            $location = (string) $client->getResponse()->headers->get('Location');
            self::assertStringContainsString('_rol_onizleme=', $location, $role->value);
            $client->request('GET', $location);
            $client->followRedirects();
            if ($client->getResponse()->isRedirect()) {
                $client->followRedirect();
            }
            $client->followRedirects(false);
            self::assertTrue($client->getResponse()->isSuccessful(), $role->value.' → '.$client->getRequest()->getPathInfo().' '.$client->getResponse()->getStatusCode());
            self::assertSelectorExists('[data-testid="role-preview-bar"]', $role->value.' '.$client->getRequest()->getPathInfo());
            $client->request('GET', '/yonetim/rol-olarak-gez?_rol_onizleme=_exit');
        }
        self::assertTrue($this->user(RolePreviewRole::Parent->email())->isDemo());
        // Başöğretmen ve uzman öğretmen de mesleki profille gelir; öğretmen ilk giriş adımına takılmaz.
        $profiles = static::getContainer()->get(\App\Repository\TeacherProfessionalProfileRepository::class);
        self::assertInstanceOf(\App\Repository\TeacherProfessionalProfileRepository::class, $profiles);
        foreach ([RolePreviewRole::Teacher, RolePreviewRole::HeadTeacher, RolePreviewRole::ExpertTeacher] as $teacherRole) {
            self::assertNotNull($profiles->findOneBy(['user' => $this->user($teacherRole->email())]), $teacherRole->value);
        }

        // Kurum: the demo school with its 5-A class, the demo teacher and the demo student.
        $client->loginUser($this->scenario()->superAdmin('rpv_kurum'.bin2hex(random_bytes(3)).'@example.com'));
        $crawler = $client->request('GET', '/yonetim/rol-olarak-gez');
        $client->submit($crawler->filter('form[action="/yonetim/rol-olarak-gez/kurum"]')->form());
        $client->request('GET', (string) $client->getResponse()->headers->get('Location'));
        $client->request('GET', '/kurum/siniflar');
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('5-A', $html);
        self::assertMatchesRegularExpression('#5-A.*?5\. sınıf.*?A\s*1\s*1\s*Aktif#su', (string) preg_replace('/\s+/', ' ', strip_tags($html)), 'One teacher and one student in 5-A.');
        $client->request('GET', '/kurum/ogrenciler');
        self::assertStringContainsString('Demo', (string) $client->getResponse()->getContent());
        $client->request('GET', '/yonetim/rol-olarak-gez?_rol_onizleme=_exit');
    }

    public function testOnlySuperAdminAndOnlyDemoTargets(): void
    {
        $client = static::createClient();
        foreach ([UserRole::Admin, UserRole::Moderator, UserRole::Teacher, UserRole::Student] as $role) {
            $client->loginUser($this->scenario()->activeUser('rpv_no_'.strtolower($role->name).bin2hex(random_bytes(3)).'@example.com', $role));
            $client->request('GET', '/yonetim/rol-olarak-gez');
            self::assertSame(403, $client->getResponse()->getStatusCode(), $role->name);
            $client->request('POST', '/yonetim/rol-olarak-gez/ogrenci');
            self::assertSame(403, $client->getResponse()->getStatusCode(), $role->name);
        }

        // A Super Admin cannot switch into a real account.
        $real = $this->scenario()->activeUser('rpv_real_'.bin2hex(random_bytes(3)).'@example.com', UserRole::Student);
        $client->loginUser($this->scenario()->superAdmin('rpv_sa2_'.bin2hex(random_bytes(3)).'@example.com'));
        $client->request('GET', '/?_rol_onizleme='.rawurlencode($real->getNormalizedEmail()));
        self::assertSame(403, $client->getResponse()->getStatusCode());
    }

    private function grade(User $student): int
    {
        $this->em()->clear();
        $profile = $this->em()->getRepository(StudentProfile::class)->findOneBy(['user' => $student->getId()]);
        self::assertInstanceOf(StudentProfile::class, $profile);

        return $profile->getGradeLevel()->value;
    }

    private function user(string $email): User
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['normalizedEmail' => $email]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    private function scenario(): CommerceScenario
    {
        return new CommerceScenario(static::getContainer(), $this->em());
    }
}
