<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Enum\GradeLevel;
use App\Enum\TeacherAssignmentRole;
use App\Enum\UserRole;
use App\Service\Admin\AdminPagination;
use App\Tests\Support\HomeworkTestFixtures;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class AdminHomeworkOverviewTest extends WebTestCase
{
    use HomeworkTestFixtures;

    public function testEmptyOverviewIsReadableForSuperAdminOnly(): void
    {
        $client = static::createClient();
        $this->rebindDeliveryFixtures();
        $this->cleanupHomework();

        $sa = $this->superAdmin('hw-admin-empty-sa@example.com');
        $client->loginUser($sa);
        $client->request('GET', '/yonetim/bolum/odevler');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Ödev ve projeler');
        self::assertSelectorTextContains('body', 'Henüz atanmış ödev yok.');
        self::assertSelectorNotExists('.admin-stage');
        self::assertSelectorNotExists('[data-testid="admin-homework-row"]');
    }

    public function testOverviewShowsAssignmentRowsWithSubmittedTotalsOnly(): void
    {
        $client = static::createClient();
        $this->rebindDeliveryFixtures();
        $this->cleanupHomework();

        $ctx = $this->homeworkContext('hw-admin-overview');
        [$submitted, $draft] = $this->enrollStudents($ctx, 2);
        $this->freezeClock();
        $assignment = $this->assignClassroomHomework($ctx, 'Kesirler ödevi');
        $submission = $this->studentSubmit($submitted->getUser(), $assignment, 'Gizli gönderilmiş yanıt SECRET_BODY_A');
        $this->studentDraft($draft->getUser(), $assignment, 'Gizli teslim taslağı SECRET_DRAFT_B');
        $this->persistDraft($ctx, 'Atanmamış ödev taslağı SECRET_TITLE_C');
        $this->homeworkEvaluationManager()->record(
            $ctx['teacher'],
            $submission->getId(),
            'reviewed',
            'Gizli değerlendirme SECRET_FEEDBACK_D',
            null,
        );

        $second = $this->classroomManager()->create(
            $ctx['year'],
            $ctx['owner'],
            'İkinci Sınıf',
            GradeLevel::Grade9,
            'hw_admin_cls2',
            'B',
            40,
        );
        $this->teacherManager()->assign(
            $second,
            $ctx['owner'],
            $ctx['teacherMembership'],
            TeacherAssignmentRole::AssistantTeacher,
            'hw_admin_cls2',
        );
        $secondCtx = [
            'owner' => $ctx['owner'],
            'institution' => $ctx['institution'],
            'classroom' => $second,
            'teacher' => $ctx['teacher'],
            'teacherMembership' => $ctx['teacherMembership'],
            'sa' => $ctx['sa'],
            'year' => $ctx['year'],
        ];
        [$otherStudent] = $this->enrollStudents($secondCtx, 1);
        $otherAssignment = $this->assignClassroomHomework($secondCtx, 'İkinci sınıf ödevi');
        $this->studentSubmit($otherStudent->getUser(), $otherAssignment, 'Diğer sınıf SECRET_BODY_E');

        $this->resetClock();
        $client->loginUser($ctx['sa']);
        $crawler = $client->request('GET', '/yonetim/bolum/odevler');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $rows = $crawler->filter('[data-testid="admin-homework-row"]');
        self::assertCount(2, $rows);

        $first = $this->rowByTitle($crawler, 'İkinci sınıf ödevi');
        self::assertSame($ctx['institution']->getName(), $first->filter('.tl-hw2-row__inst')->text());
        self::assertSame('İkinci Sınıf', $first->filter('.tl-hw2-row__class')->text());
        self::assertSame('Atandı', trim($first->filter('.tl-hw2-row__status')->text()));
        self::assertSame('1', trim($first->filter('[data-testid="admin-homework-submissions"]')->text()));

        $secondRow = $this->rowByTitle($crawler, 'Kesirler ödevi');
        self::assertSame($ctx['classroom']->getName(), $secondRow->filter('.tl-hw2-row__class')->text());
        self::assertSame('1', trim($secondRow->filter('[data-testid="admin-homework-submissions"]')->text()));

        foreach ([
            'Gizli gönderilmiş yanıt SECRET_BODY_A',
            'Gizli teslim taslağı SECRET_DRAFT_B',
            'Atanmamış ödev taslağı SECRET_TITLE_C',
            'Gizli değerlendirme SECRET_FEEDBACK_D',
            'Diğer sınıf SECRET_BODY_E',
            $submitted->getUser()->getEmail(),
            $draft->getUser()->getEmail(),
            $otherStudent->getUser()->getEmail(),
        ] as $privateValue) {
            self::assertStringNotContainsString($privateValue, $crawler->html());
        }
    }

    public function testEqualAssignedAtOrderIsDeterministicAndPaginationUsesDbBounds(): void
    {
        $client = static::createClient();
        $this->rebindDeliveryFixtures();
        $this->cleanupHomework();

        $ctx = $this->homeworkContext('hw-admin-page');
        $this->enrollStudents($ctx, 1);
        $this->freezeClock('2026-11-10 09:00:00');
        $older = $this->assignClassroomHomework($ctx, 'Eşit zaman A');
        $newer = $this->assignClassroomHomework($ctx, 'Eşit zaman B');
        $sameInstant = '2026-11-10 09:00:00';
        $this->em->getConnection()->executeStatement(
            'UPDATE homework_assignments SET assigned_at = :at WHERE id IN (:a, :b)',
            [
                'at' => $sameInstant,
                'a' => $older->getId()->toBinary(),
                'b' => $newer->getId()->toBinary(),
            ],
        );
        $this->em->clear();
        $this->resetClock();

        $client->loginUser($ctx['sa']);
        $crawler = $client->request('GET', '/yonetim/bolum/odevler');
        $titles = $crawler->filter('[data-testid="admin-homework-row"] .aui-hw__title')
            ->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(['Eşit zaman B', 'Eşit zaman A'], $titles);

        $this->freezeClock('2026-11-10 10:00:00');
        for ($i = 1; $i <= AdminPagination::DEFAULT_PAGE_SIZE; ++$i) {
            $this->assignClassroomHomework($ctx, \sprintf('Sayfa dolgu %02d', $i));
        }
        $this->resetClock();

        $page1 = $client->request('GET', '/yonetim/bolum/odevler');
        self::assertResponseIsSuccessful();
        self::assertCount(AdminPagination::DEFAULT_PAGE_SIZE, $page1->filter('[data-testid="admin-homework-row"]'));
        self::assertSelectorExists('[data-testid="admin-homework-pagination"]');

        $page2 = $client->request('GET', '/yonetim/bolum/odevler?page=2');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $page2->filter('[data-testid="admin-homework-row"]'));

        $client->request('GET', '/yonetim/bolum/odevler?page=99');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $client->getCrawler()->filter('[data-testid="admin-homework-row"]'));
    }

    public function testUnauthorizedRolesCannotReadOverview(): void
    {
        $client = static::createClient();
        $this->rebindDeliveryFixtures();
        $this->cleanupHomework();
        $ctx = $this->homeworkContext('hw-admin-deny');
        $this->enrollStudents($ctx, 1);
        $this->freezeClock();
        $this->assignClassroomHomework($ctx, 'Gizli yönetim özeti');
        $this->resetClock();

        $admin = $this->activeUser('hw-admin-plain@example.com');
        $admin->addGlobalRole(UserRole::Admin);
        $this->users->save($admin);
        $client->loginUser($admin);
        $client->request('GET', '/yonetim/bolum/odevler');
        self::assertResponseStatusCodeSame(403);

        $client->loginUser($ctx['teacher']);
        $client->request('GET', '/yonetim/bolum/odevler');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/ogretmen/odevler');
        self::assertResponseIsSuccessful();

        $client->restart();
        $client->request('GET', '/yonetim/bolum/odevler');
        self::assertResponseRedirects('/giris');
    }

    private function rowByTitle(Crawler $crawler, string $title): Crawler
    {
        $row = $crawler->filter('[data-testid="admin-homework-row"]')->reduce(
            static fn (Crawler $node): bool => str_contains($node->text(), $title),
        );
        self::assertCount(1, $row, $title);

        return $row;
    }

    protected function tearDown(): void
    {
        $this->resetClock();
        if (isset($this->em)) {
            $this->rebindDeliveryFixtures();
            $this->cleanupHomework();
        }
        parent::tearDown();
    }
}
