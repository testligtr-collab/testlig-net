<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\StaffSection;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Security\AdminAuthorization;
use App\Security\RoleSectionPolicy;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Rol bölümleri: Süper Yönetici kısıtlı yönetici rolleri için bölümleri açıp kapatır (31.12.2026).
 */
final class AdminRoleSectionsHttpTest extends WebTestCase
{
    public function testOnlySuperAdminOpensThePageAndDefaultsAreOpen(): void
    {
        $client = static::createClient();
        $sa = $this->user('rsec-sa@example.com', UserRole::SuperAdmin);
        $admin = $this->user('rsec-admin@example.com', UserRole::Admin);
        $moderator = $this->user('rsec-mod@example.com', UserRole::Moderator);

        foreach ([$admin, $moderator] as $denied) {
            $client->loginUser($denied);
            $client->request('GET', '/yonetim/rol-bolumleri');
            self::assertResponseStatusCodeSame(403);
        }

        $client->loginUser($sa);
        $client->request('GET', '/yonetim/rol-bolumleri');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Rol bölümleri');
        self::assertSelectorTextContains('body', 'Yetki sırası');
        self::assertCount(\count(StaffSection::cases()) * 3, $client->getCrawler()->filter('input[name="open[]"][checked]'));
        self::assertSelectorExists('a[href="/yonetim/rol-bolumleri"]');
    }

    public function testClosingASectionHidesItForThatRoleOnlyAndResetReopens(): void
    {
        $client = static::createClient();
        $sa = $this->user('rsec-sa2@example.com', UserRole::SuperAdmin);
        $expert = $this->user('rsec-expert@example.com', UserRole::ExpertTeacher);
        $moderator = $this->user('rsec-mod2@example.com', UserRole::Moderator);

        $client->loginUser($expert);
        $client->request('GET', '/yonetim/sorular');
        self::assertResponseIsSuccessful();

        $client->loginUser($sa);
        $crawler = $client->request('GET', '/yonetim/rol-bolumleri');
        $token = (string) $crawler->filter('form[action="/yonetim/rol-bolumleri"] input[name="_token"]')->attr('value');
        $open = [];
        foreach (StaffSection::cases() as $section) {
            foreach (StaffSection::staffRoles() as $role) {
                if (!(UserRole::ExpertTeacher === $role && StaffSection::Questions === $section)) {
                    $open[] = $role->value.'|'.$section->value;
                }
            }
        }
        $client->request('POST', '/yonetim/rol-bolumleri', ['_token' => $token, 'action' => 'save', 'open' => $open]);
        self::assertResponseRedirects('/yonetim/rol-bolumleri');
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Rol bölümleri kaydedildi.');
        self::assertSelectorNotExists('input[value="ROLE_EXPERT_TEACHER|questions"][checked]');
        self::assertSame(1, $this->auditCount());

        $client->loginUser($expert);
        $client->request('GET', '/yonetim/sorular');
        self::assertResponseStatusCodeSame(403);
        $client->loginUser($moderator);
        $client->request('GET', '/yonetim/sorular');
        self::assertResponseIsSuccessful();

        $client->loginUser($sa);
        $crawler = $client->request('GET', '/yonetim/rol-bolumleri');
        $token = $crawler->filter('input[name="_token"]')->attr('value');
        $client->request('POST', '/yonetim/rol-bolumleri', ['_token' => $token, 'action' => 'reset']);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Bütün bölümler yeniden açıldı.');
        $client->loginUser($expert);
        $client->request('GET', '/yonetim/sorular');
        self::assertResponseIsSuccessful();
    }

    public function testModeratorWritesQuestionsAndHandlesSupportByDefaultButTeacherNever(): void
    {
        $client = static::createClient();
        $moderator = $this->user('rsec-mod3@example.com', UserRole::Moderator);
        $teacher = $this->user('rsec-teacher@example.com', UserRole::Teacher);
        /** @var AdminAuthorization $auth */
        $auth = static::getContainer()->get(AdminAuthorization::class);
        self::assertTrue($auth->canAuthorQuestions($moderator));
        self::assertTrue($auth->canAuthorTests($moderator));
        self::assertTrue($auth->canManageSupport($moderator));
        self::assertTrue($auth->canManageTigi($moderator));
        self::assertTrue($auth->canViewStaffReports($moderator));
        self::assertFalse($auth->canViewQuestionBank($teacher));
        self::assertFalse($auth->canManageSupport($teacher));
        self::assertFalse($auth->canViewStaffReports($teacher));

        $client->request('GET', '/');
        /** @var RoleSectionPolicy $policy */
        $policy = static::getContainer()->get(RoleSectionPolicy::class);
        self::assertTrue($policy->isOpenForRole(UserRole::Moderator, StaffSection::Support));
    }

    private function auditCount(): int
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);

        return (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM security_audit_events WHERE action = ?', [SecurityAuditAction::RoleSectionsChanged->value]);
    }

    private function user(string $email, UserRole $role): User
    {
        $container = static::getContainer();
        /** @var UserFactory $factory */
        $factory = $container->get(UserFactory::class);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Rol', 'Bolum', $initial);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        /** @var UserRepository $users */
        $users = $container->get(UserRepository::class);
        $users->save($user);

        return $user;
    }

    protected function tearDown(): void
    {
        try {
            /** @var EntityManagerInterface $em */
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $c = $em->getConnection();
            $c->executeStatement('DELETE FROM role_section_settings');
            $c->executeStatement("DELETE FROM security_audit_events WHERE action = 'role_sections_changed'");
            $c->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'rsec-%@example.com'");
        } catch (\Throwable) {
        }
        parent::tearDown();
    }
}
