<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\TigiSettingRepository;
use App\Repository\TigiUnansweredDayRepository;
use App\Repository\UserRepository;
use App\Service\UserFactory;
use App\Tigi\TigiSeedService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class TigiWidgetHttpTest extends WebTestCase
{
    private const PASSWORD = 'Guclu-Parola-123!';

    public function testWidgetPayloadRolesHideAndAnonymousCounter(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->purge();
        $super = $this->user('g85c-sa@example.com', UserRole::SuperAdmin);
        $student = $this->user('g85c-student@example.com', UserRole::Student);
        $teacher = $this->user('g85c-teacher@example.com', UserRole::Teacher);
        $seed = static::getContainer()->get(TigiSeedService::class);
        self::assertInstanceOf(TigiSeedService::class, $seed);
        $seed->run($seed->defaultFile(), true, $super);

        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->disableReboot();
        $client->request('GET', '/gizlilik');
        self::assertResponseIsSuccessful();
        self::assertNull($client->getResponse()->headers->get('Set-Cookie'));
        $client->request('GET', '/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertNull($client->getResponse()->headers->get('Set-Cookie'));

        $home = $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-controller="tigi"]');
        $guest = $this->payload($home);
        self::assertNotContains('ogrenci', array_column($guest['yanitlar'], 'section'));
        self::assertNotContains('ogretmen', array_column($guest['yanitlar'], 'section'));
        self::assertNotContains('ucret', array_column($guest['yanitlar'], 'source_id'));
        self::assertContains('nedir', array_column($guest['yanitlar'], 'source_id'));
        self::assertTrue($guest['gizlenebilir']);
        self::assertFalse($guest['mobil_gizli']);
        self::assertNull($guest['hesap']);

        $client->loginUser($student);
        $studentHome = $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $studentPayload = $this->payload($studentHome);
        self::assertSame('ogrenci', $studentPayload['rol']);
        self::assertContains('ogrenci', array_column($studentPayload['yanitlar'], 'section'));
        self::assertNotContains('ogretmen', array_column($studentPayload['yanitlar'], 'section'));
        $prefs = $client->request('GET', '/hesabim/tercihler');
        self::assertResponseIsSuccessful();
        $prefToken = (string) $prefs->filter('input[name="_token"]')->attr('value');
        $client->request('POST', '/hesabim/tercihler', ['_token' => 'bad', 'whatsapp' => '1']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/hesabim/tercihler', ['_token' => $prefToken, 'whatsapp' => '1']);
        self::assertResponseRedirects('/hesabim/tercihler');
        $afterPref = $this->payload($client->request('GET', '/'));
        self::assertFalse($afterPref['hesap']['tigi']);
        self::assertTrue($afterPref['hesap']['whatsapp']);

        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->disableReboot();
        $client->loginUser($teacher);
        $teacherHome = $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $teacherPayload = $this->payload($teacherHome);
        self::assertSame('ogretmen', $teacherPayload['rol']);
        self::assertContains('ogretmen', array_column($teacherPayload['yanitlar'], 'section'));
        self::assertNotContains('ogrenci', array_column($teacherPayload['yanitlar'], 'section'));

        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->request('POST', '/tigi/olay', ['_token' => 'bad'], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(403);

        $home = $client->request('GET', '/');
        $token = $this->payload($home)['token'];
        $client->request('POST', '/tigi/olay', ['_token' => $token, 'website' => '', 'soru' => 'gizli'], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(400);

        $before = $this->unanswered();
        $client->request('POST', '/tigi/olay', ['_token' => $token, 'website' => ''], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(204);
        self::assertSame($before + 1, $this->unanswered());

        $settings = static::getContainer()->get(TigiSettingRepository::class);
        $users = static::getContainer()->get(UserRepository::class);
        $manager = static::getContainer()->get(\App\Tigi\TigiAdminManager::class);
        self::assertInstanceOf(TigiSettingRepository::class, $settings);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(\App\Tigi\TigiAdminManager::class, $manager);
        $row = $settings->findCurrent();
        $actor = $users->findOneByEmail('g85c-sa@example.com');
        self::assertNotNull($row);
        self::assertInstanceOf(User::class, $actor);
        $manager->saveSettings($actor->getId(), false, $row->getGreetingText(), $row->getUnknownText(), $row->getOffTopicText(), $row->getPersonalWarningText(), $row->allowsUserHide(), $row->isMobileHiddenDefault());

        $client->request('GET', '/');
        self::assertSelectorNotExists('[data-controller="tigi"]');

        $manager->saveSettings($actor->getId(), true, $row->getGreetingText(), $row->getUnknownText(), $row->getOffTopicText(), $row->getPersonalWarningText(), $row->allowsUserHide(), $row->isMobileHiddenDefault());
        $client->request('GET', '/');
        self::assertSelectorExists('[data-controller="tigi"]');
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Crawler $crawler): array
    {
        $json = html_entity_decode($crawler->filter('#tigi-kb')->text(), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $payload = json_decode($json, true);
        self::assertIsArray($payload);

        return $payload;
    }

    private function unanswered(): int
    {
        $days = static::getContainer()->get(TigiUnansweredDayRepository::class);
        self::assertInstanceOf(TigiUnansweredDayRepository::class, $days);

        return $days->sumLastDays(30, new \DateTimeImmutable('now'));
    }

    private function purge(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        $connection->executeStatement('DELETE FROM tigi_unanswered_days');
        $connection->executeStatement('DELETE FROM user_tigi_preferences');
        $connection->executeStatement('DELETE FROM tigi_answers');
        $connection->executeStatement('DELETE FROM tigi_chips');
        $connection->executeStatement('DELETE FROM tigi_settings');
        $connection->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'g85c-%@example.com'");
        $em->clear();
        $widgetCache = static::getContainer()->get(\App\Tigi\TigiWidgetCache::class);
        self::assertInstanceOf(\App\Tigi\TigiWidgetCache::class, $widgetCache);
        $widgetCache->invalidate();
    }

    private function user(string $email, UserRole $role): User
    {
        $factory = static::getContainer()->get(UserFactory::class);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        self::assertInstanceOf(UserRepository::class, $users);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, self::PASSWORD, 'Ad', 'Soyad', $initial);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        $users->save($user);

        return $user;
    }
}
