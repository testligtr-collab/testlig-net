<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\InstitutionMembership;
use App\Entity\User;
use App\Tests\Support\HomeworkTestFixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Role home pages over HTTP: teacher block on /calisma-alani, pending homework on /ogrenci and
 * "Yapılacaklar" on /kurum. Every number belongs to the signed-in actor's own scope.
 */
final class PanelHomeHttpTest extends WebTestCase
{
    use HomeworkTestFixtures;

    private const PASSWORD = 'Guclu-Parola-123!';
    private const NOW_UTC = '2026-11-10 09:00:00';
    private const AFTER_DUE_UTC = '2026-11-13 09:00:00';

    private ?string $frozenUtc = null;

    protected function setUp(): void
    {
        $this->frozenUtc = null;
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->rebindDeliveryFixtures();
        $this->cleanupHomework();
    }

    protected function tearDown(): void
    {
        $this->resetClock();
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->rebindDeliveryFixtures();
        $this->cleanupHomework();
        parent::tearDown();
    }

    public function testTeacherBlockShowsOwnClassroomsAndPendingEvaluationsOnly(): void
    {
        $s = $this->scenario('phh-t', 'Kesirler ödevi', 2);
        $submission = $this->studentSubmit($s['users'][0], $s['assignment'], 'Gizli öğrenci yanıtı');
        $other = $this->homeworkContext('phh-x');

        $client = $this->clientFor($s['ctx']['teacher']->getEmail());
        $crawler = $client->request('GET', '/calisma-alani');
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        self::assertCount(1, $crawler->filter('[data-section="teacher"]'));
        self::assertSame(['2', '1', '1'], [
            $this->metric($crawler, 'students'),
            $this->metric($crawler, 'pending'),
            $this->metric($crawler, 'homework'),
        ]);
        self::assertCount(1, $crawler->filter('[data-section="teacher"] a[href="/ogretmen/odevler/teslim/'.$submission->getId()->toRfc4122().'"]'));
        self::assertCount(0, $crawler->filter('[data-section="teacher"] a.btn--create'));
        self::assertCount(1, $crawler->filter('.pui-page-head__actions a.pui-btn--solid[href="/ogretmen/odevler/yeni"]'));
        self::assertSame('Hepsini gör', trim($crawler->filter('[data-section="teacher"] a[href="/ogretmen/odevler"]')->text()));
        self::assertStringContainsString('phh-t 9-A', $crawler->filter('[data-classroom-card]')->text());
        self::assertStringNotContainsString('Gizli öğrenci yanıtı', $html);
        self::assertStringNotContainsString('phh-x 9-A', $html);
        self::assertCount(0, $crawler->filter('.ws-tabs'), 'a classroom-only actor has a single view');

        foreach (['inceleme', 'soru-cevap', 'uretim', 'bilinmeyen', ''] as $view) {
            $client->request('GET', '/calisma-alani?gorunum='.$view);
            self::assertResponseStatusCodeSame(404, 'unauthorized view '.$view);
        }
        $client->request('GET', '/calisma-alani?gorunum=hepsi');
        self::assertResponseIsSuccessful();

        $client = $this->clientFor($other['teacher']->getEmail());
        $crawler = $client->request('GET', '/calisma-alani');
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('phh-x 9-A', $html);
        self::assertStringNotContainsString('phh-t 9-A', $html);
        self::assertStringNotContainsString('Kesirler ödevi', $html);
        self::assertSame(['0', '0', '0'], [
            $this->metric($crawler, 'students'),
            $this->metric($crawler, 'pending'),
            $this->metric($crawler, 'homework'),
        ]);
        self::assertCount(0, $crawler->filter('a[href^="/ogretmen/odevler/teslim/"]'));
    }

    public function testStudentHomeListsOwnOpenUnsubmittedHomeworkOnly(): void
    {
        $s = $this->scenario('phh-s', 'Açık ödev', 2);
        [$first, $second] = $s['users'];
        $this->studentSubmit($second, $s['assignment']);
        $other = $this->homeworkContext('phh-s2');
        $this->enrollStudents($other, 1);
        $this->assignClassroomHomework($other, 'Yabancı ödev');
        $href = '/ogrenci/odevler/'.$s['assignment']->getId()->toRfc4122();

        $client = $this->clientFor($first->getEmail());
        $crawler = $client->request('GET', '/ogrenci');
        self::assertResponseIsSuccessful();
        self::assertSame('Kaldığın yerden devam et', trim($crawler->filter('#continue-heading')->text()));
        $section = $crawler->filter('[data-section="pending-homework"]');
        self::assertCount(1, $section);
        self::assertCount(1, $section->filter('a[href="'.$href.'"]'));
        self::assertStringContainsString('Açık ödev', $section->text());
        self::assertStringNotContainsString('Yabancı ödev', (string) $client->getResponse()->getContent());
        $result = $crawler->filter('[data-section="last-result"]');
        self::assertCount(1, $result, 'result card always shown');
        self::assertStringContainsString('Henüz tamamlanmış bir test sonucun yok.', $result->text(), 'no finished test, empty result card');

        $client = $this->clientFor($second->getEmail());
        $crawler = $client->request('GET', '/ogrenci');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-section="pending-homework"] a[href="'.$href.'"]'), 'submitted homework is not pending');
        self::assertStringContainsString('Bekleyen ödev yok', $crawler->filter('[data-section="pending-homework"]')->text());

        $this->frozenUtc = self::AFTER_DUE_UTC;
        $client = $this->clientFor($first->getEmail());
        $crawler = $client->request('GET', '/ogrenci');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-section="pending-homework"] a[href="'.$href.'"]'), 'closed homework is not pending');
        self::assertStringContainsString('Bekleyen ödev yok', $crawler->filter('[data-section="pending-homework"]')->text());
    }

    public function testInstitutionOverviewShowsOnlyItsOwnSetupWork(): void
    {
        $staffed = $this->homeworkContext('phh-i');
        [$owner] = $this->readyClassroom('phh-j');

        $client = $this->clientFor($staffed['owner']->getEmail());
        $crawler = $client->request('GET', '/kurum');
        self::assertResponseIsSuccessful();
        $todo = $crawler->filter('[data-section="todo"]');
        self::assertCount(1, $todo);
        self::assertStringContainsString('Bekleyen kurulum işi yok.', $todo->text());

        $client = $this->clientFor($owner->getEmail());
        $crawler = $client->request('GET', '/kurum');
        self::assertResponseIsSuccessful();
        $todo = $crawler->filter('[data-section="todo"]');
        self::assertStringContainsString('1 sınıfta öğretmen yok', $todo->text());
        self::assertCount(1, $todo->filter('a[href="/kurum/siniflar"]'));
        self::assertStringNotContainsString('öğretmen daveti bekliyor', $todo->text());
    }

    /**
     * @return array{
     *     ctx: array{owner: User, sa: User, institution: \App\Entity\Institution, year: \App\Entity\AcademicYear, classroom: \App\Entity\Classroom, teacher: User, teacherMembership: InstitutionMembership, assignment: \App\Entity\ClassroomTeacherAssignment},
     *     users: list<User>,
     *     assignment: \App\Entity\HomeworkAssignment
     * }
     */
    private function scenario(string $prefix, string $title, int $students): array
    {
        $ctx = $this->homeworkContext($prefix);
        $memberships = $this->enrollStudents($ctx, $students);
        $this->freezeClock(self::NOW_UTC);
        $assignment = $this->assignClassroomHomework($ctx, $title);
        $this->frozenUtc = self::NOW_UTC;

        return [
            'ctx' => $ctx,
            'users' => array_map(static fn (InstitutionMembership $membership): User => $membership->getUser(), $memberships),
            'assignment' => $assignment,
        ];
    }

    private function clientFor(string $email): KernelBrowser
    {
        // Log in on real time; the fixed clock only applies to the page requests under test.
        $this->resetClock();
        self::ensureKernelShutdown();
        $client = static::createClient();
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => self::PASSWORD,
        ]));
        if (null !== $this->frozenUtc) {
            $this->freezeClock($this->frozenUtc);
        }

        return $client;
    }

    private function metric(Crawler $crawler, string $key): string
    {
        return trim($crawler->filter('[data-teacher-metric="'.$key.'"] .workspace-metric__value')->text());
    }
}
