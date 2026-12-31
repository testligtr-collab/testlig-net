<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\RegistrationRequest;
use App\Entity\LegalConsent;
use App\Entity\User;
use App\Enum\RegistrationFlow;
use App\Enum\UserRole;
use App\EventSubscriber\LegalConsentGateSubscriber;
use App\Legal\LegalConsentRecorder;
use App\Legal\LegalDocumentVersions;
use App\Repository\LegalConsentRepository;
use App\Repository\UserRepository;
use App\Service\ParentStudentLinkCodeManager;
use App\Service\RegistrationService;
use App\Service\UserAccountLifecycle;
use App\Service\UserFactory;
use App\Tests\Support\QuestionBankDbCleanup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * KVKK: acceptance of the terms of use and privacy notice is stored with the text version.
 */
final class LegalConsentTest extends WebTestCase
{
    protected function setUp(): void
    {
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    public function testRegistrationStoresAcceptedTextVersions(): void
    {
        self::bootKernel();
        $service = static::getContainer()->get(RegistrationService::class);
        self::assertInstanceOf(RegistrationService::class, $service);
        $request = new RegistrationRequest();
        $request->firstName = 'Ayşe';
        $request->lastName = 'Yılmaz';
        $request->email = 'kvkk-kayit@example.test';
        $request->plainPassword = 'Guclu-Parola-123!';
        $request->flow = RegistrationFlow::Parent;
        $request->agreeTerms = true;
        $service->register($request);

        $rows = $this->consentsFor('kvkk-kayit@example.test');
        self::assertCount(2, $rows);
        $versions = $this->versions()->current();
        foreach ($rows as $row) {
            self::assertSame(LegalConsent::CHANNEL_REGISTRATION, $row->getChannel());
            self::assertSame($versions[$row->getDocumentKey()]['version'], $row->getDocumentVersion());
        }
    }

    public function testStudentRegistrationAlsoStoresGuardianDeclaration(): void
    {
        self::bootKernel();
        $service = static::getContainer()->get(RegistrationService::class);
        self::assertInstanceOf(RegistrationService::class, $service);
        $request = new RegistrationRequest();
        $request->firstName = 'Can';
        $request->lastName = 'Yılmaz';
        $request->email = 'kvkk-ogrenci@example.test';
        $request->plainPassword = 'Guclu-Parola-123!';
        $request->flow = RegistrationFlow::Student;
        $request->agreeTerms = true;
        $request->guardianConsent = true;
        $service->register($request);

        $keys = array_map(static fn (LegalConsent $row): string => $row->getDocumentKey(), $this->consentsFor('kvkk-ogrenci@example.test'));
        sort($keys);
        self::assertSame(['gizlilik', 'kullanim-kosullari', LegalConsent::DOCUMENT_PARENT_CONSENT], $keys);
    }

    public function testParentLinkRequiresAndStoresParentConsent(): void
    {
        $student = $this->createActive('kvkk-cocuk@example.test', UserRole::Student);
        $this->createActive('kvkk-veli@example.test');
        self::bootKernel();
        $codes = static::getContainer()->get(ParentStudentLinkCodeManager::class);
        self::assertInstanceOf(ParentStudentLinkCodeManager::class, $codes);
        $issued = $codes->issue($this->fresh($student->getEmail()));
        self::ensureKernelShutdown();

        $client = static::createClient();
        $client->loginUser($this->fresh('kvkk-veli@example.test'));
        $crawler = $client->request('GET', '/veli/baglan');
        $client->submit($crawler->selectButton('Bağlantı kodunu gir')->form(['code' => $issued->displayCode]));
        self::assertResponseRedirects('/veli/baglan');
        self::assertCount(0, $this->consentsFor('kvkk-cocuk@example.test'), 'No link and no consent without the box.');

        $crawler = $client->request('GET', '/veli/baglan');
        $client->submit($crawler->selectButton('Bağlantı kodunu gir')->form(['code' => $issued->displayCode, 'veli_onayi' => '1']));
        self::assertResponseRedirects('/veli');
        $rows = $this->consentsFor('kvkk-cocuk@example.test');
        self::assertCount(1, $rows);
        self::assertSame(LegalConsent::DOCUMENT_PARENT_CONSENT, $rows[0]->getDocumentKey());
        self::assertSame(LegalConsent::CHANNEL_PARENT_LINK, $rows[0]->getChannel());
        self::assertSame('kvkk-veli@example.test', $rows[0]->getGivenBy()?->getEmail());
    }

    public function testConsentPageRecordsAcceptanceAndSendsUserBack(): void
    {
        $user = $this->createActive('kvkk-onay@example.test');
        $client = static::createClient();
        $client->loginUser($this->fresh($user->getEmail()));

        $crawler = $client->request('GET', '/hesabim/onay');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="legal-consent-form"]');
        $token = (string) $crawler->filter('[data-testid="legal-consent-form"] input[name="_token"]')->attr('value');

        $client->request('POST', '/hesabim/onay', ['_token' => $token]);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $this->consentsFor('kvkk-onay@example.test'));

        $client->request('POST', '/hesabim/onay', ['_token' => $token, 'kabul' => '1']);
        self::assertResponseRedirects('/hesabim');
        $rows = $this->consentsFor('kvkk-onay@example.test');
        self::assertCount(2, $rows);
        self::assertSame(LegalConsent::CHANNEL_RECONSENT, $rows[0]->getChannel());

        $client->request('GET', '/hesabim/onay');
        self::assertResponseRedirects('/hesabim');
    }

    public function testGateSendsUserWithoutConsentToConsentPageOnce(): void
    {
        $user = $this->createActive('kvkk-kapi@example.test');
        self::bootKernel();
        $container = static::getContainer();
        $fresh = $this->fresh($user->getEmail());
        $tokens = $container->get(TokenStorageInterface::class);
        self::assertInstanceOf(TokenStorageInterface::class, $tokens);
        $tokens->setToken(new UsernamePasswordToken($fresh, 'main', $fresh->getRoles()));
        $security = $container->get(Security::class);
        self::assertInstanceOf(Security::class, $security);
        $recorder = $container->get(LegalConsentRecorder::class);
        self::assertInstanceOf(LegalConsentRecorder::class, $recorder);
        $urls = $container->get(UrlGeneratorInterface::class);
        self::assertInstanceOf(UrlGeneratorInterface::class, $urls);
        $gate = new LegalConsentGateSubscriber($security, $recorder, $this->versions(), $urls, true);
        $session = new Session(new MockArraySessionStorage());

        $event = $this->pageView($session, 'app_account', '/hesabim?x=1');
        $gate->onRequest($event);
        self::assertNotNull($event->getResponse());
        self::assertSame('/hesabim/onay', $event->getResponse()->headers->get('Location'));
        self::assertSame('/hesabim?x=1', $session->get(LegalConsentGateSubscriber::SESSION_RETURN));

        $legal = $this->pageView($session, 'app_legal_privacy', '/gizlilik');
        $gate->onRequest($legal);
        self::assertNull($legal->getResponse(), 'Legal texts stay readable before consent.');

        $post = $this->pageView($session, 'app_account', '/hesabim', 'POST');
        $gate->onRequest($post);
        self::assertNull($post->getResponse());

        $recorder->recordCurrent($fresh, LegalConsent::CHANNEL_RECONSENT);
        $em = $container->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->flush();
        $after = $this->pageView($session, 'app_account', '/hesabim');
        $gate->onRequest($after);
        self::assertNull($after->getResponse());
        self::assertSame($this->versions()->signature(), $session->get(LegalConsentGateSubscriber::SESSION_OK));

        $off = new LegalConsentGateSubscriber($security, $recorder, $this->versions(), $urls, false);
        $fresh2 = $this->pageView(new Session(new MockArraySessionStorage()), 'app_account', '/hesabim');
        $off->onRequest($fresh2);
        self::assertNull($fresh2->getResponse());
    }

    public function testReturnPathMustStayOnThisSite(): void
    {
        self::assertTrue(LegalConsentGateSubscriber::isSafeReturnPath('/ogrenci?ders=1'));
        self::assertFalse(LegalConsentGateSubscriber::isSafeReturnPath('//kotu.example/x'));
        self::assertFalse(LegalConsentGateSubscriber::isSafeReturnPath('/\\kotu.example'));
        self::assertFalse(LegalConsentGateSubscriber::isSafeReturnPath('https://kotu.example'));
    }

    private function pageView(Session $session, string $route, string $uri, string $method = 'GET'): RequestEvent
    {
        $request = Request::create($uri, $method, server: ['HTTP_ACCEPT' => 'text/html']);
        $request->attributes->set('_route', $route);
        $request->setSession($session);

        return new RequestEvent(static::$kernel ?? self::bootKernel(), $request, HttpKernelInterface::MAIN_REQUEST);
    }

    private function versions(): LegalDocumentVersions
    {
        if (!static::$booted) {
            self::bootKernel();
        }
        $versions = static::getContainer()->get(LegalDocumentVersions::class);
        self::assertInstanceOf(LegalDocumentVersions::class, $versions);

        return $versions;
    }

    /**
     * @return list<LegalConsent>
     */
    private function consentsFor(string $email): array
    {
        $repo = static::getContainer()->get(LegalConsentRepository::class);
        self::assertInstanceOf(LegalConsentRepository::class, $repo);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->clear();

        return $repo->findForUser($this->fresh($email));
    }

    private function createActive(string $email, UserRole $role = UserRole::Parent): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $lifecycle = static::getContainer()->get(UserAccountLifecycle::class);
        self::assertInstanceOf(UserAccountLifecycle::class, $lifecycle);
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ayşe', 'Yılmaz', $role);
        $lifecycle->markEmailVerifiedAndActivate($user);
        self::ensureKernelShutdown();

        return $user;
    }

    private function fresh(string $email): User
    {
        if (!static::$booted) {
            self::bootKernel();
        }
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $user = $users->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function purge(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $em->getConnection()->executeStatement('DELETE FROM legal_consents');
            QuestionBankDbCleanup::deleteTables($em->getConnection(), ['security_audit_events', 'users']);
        } catch (\Throwable) {
        }
        self::ensureKernelShutdown();
    }
}
