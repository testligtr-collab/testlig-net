<?php

declare(strict_types=1);

namespace App\Tests\Service\Panel;

use App\Service\Panel\PanelNavBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class PanelNavBuilderTest extends TestCase
{
    public function testStudentGroupsAndMarksTheCurrentRoute(): void
    {
        $nav = $this->builder('app_student_test_solve')->build('student');

        self::assertSame(
            ['Panelim', 'Derslerim', 'Kütüphanem', 'Oyunlar', 'Simülasyonlar', 'Testlerim', 'Ödevlerim', 'Soru-Cevap', 'Karnem', 'Rozetlerim', 'Eksik konularım', 'Yanlışlarım', 'Kaydettiklerim', 'Öğretmen notları', 'Takvim', 'Geçmişim', 'Devamsızlığım', 'Duyurular', 'Bildirimler', 'Destek', 'Profil', 'Öğretmeninden'],
            array_column($nav['items'], 'label'),
        );
        self::assertSame(['tests'], $this->currentIds($nav['items']));
        self::assertSame(['Panelim', 'Derslerim', 'Testlerim', 'Ödevlerim'], array_column($nav['primary'], 'label'));
        self::assertSame(
            ['Öğren', 'Tekrar', 'Gelişim'],
            array_values(array_filter(array_column($nav['groups'], 'label'))),
        );
        // Bell and the sidebar help card already reach these; the full mobile menu keeps them.
        $grouped = array_merge(...array_map(static fn (array $group): array => array_column($group['items'], 'id'), $nav['groups']));
        self::assertNotContains('notifications', $grouped);
        self::assertNotContains('support', $grouped);
        self::assertContains('notifications', array_column($nav['more'], 'id'));
        self::assertSame('student-mobile-nav', $nav['drawer_id']);
        self::assertSame('/r/app_student_dashboard', $nav['brand_href']);
        self::assertTrue($nav['notifications']);
        self::assertFalse($nav['search']);
        self::assertNotContains('Hesabım', array_column($nav['items'], 'label'));
        self::assertNotContains('Ana sayfa', array_column($nav['items'], 'label'));
    }

    public function testParentPrimaryTabsFollowTheMobileOrder(): void
    {
        $nav = $this->builder('app_parent_child')->build('parent');

        self::assertSame(['Panelim', 'Çocuklarım', 'Test sonuçları', 'Bildirimler', 'Destek'], array_column($nav['items'], 'label'));
        self::assertSame(['Panelim', 'Çocuklarım', 'Test sonuçları', 'Bildirimler'], array_column($nav['primary'], 'label'));
        self::assertSame(['children'], $this->currentIds($nav['items']));
        self::assertSame('parent-mobile-nav', $nav['drawer_id']);
    }

    public function testTeacherMatchesRoutePrefixesAndKeepsWorkspaceBrand(): void
    {
        $nav = $this->builder('app_teacher_homework_show')->build('teacher');

        self::assertSame(
            ['Panelim', 'Sınıflarım', 'Başarı raporu', 'Ödevlerim', 'Dokümanlarım', 'Takvim', 'İçeriklerim', 'Kişisel sınıflarım', 'Soru bankası', 'Testler', 'Soru-Cevap', 'Mesleki profil', 'Duyurular', 'Bildirimler', 'Destek', 'Oyunlar', 'Simülasyonlar', 'Sınıfım için içerik'],
            array_column($nav['items'], 'label'),
        );
        self::assertSame(['homeworks'], $this->currentIds($nav['items']));
        self::assertSame(['Panelim', 'Sınıflarım', 'Ödevlerim', 'İçeriklerim'], array_column($nav['primary'], 'label'));
        self::assertSame('/r/app_workspace_dashboard', $nav['brand_href']);
        self::assertTrue($nav['search']);
        self::assertSame('teacher-mobile-nav', $nav['drawer_id']);
    }

    public function testInstitutionUsesTheControllerSelectedItem(): void
    {
        $nav = $this->builder('app_institution_teacher_invite')->build('institution', 'teachers');

        self::assertSame(['teachers'], $this->currentIds($nav['items']));
        self::assertSame(['Genel bakış', 'Öğretmenler', 'Öğrenciler', 'Sınıflar'], array_column($nav['primary'], 'label'));
        self::assertContains('Eğitim dönemleri', array_column($nav['items'], 'label'));
        self::assertContains('Takvim', array_column($nav['items'], 'label'));
        self::assertContains('Bildirimler', array_column($nav['items'], 'label'));
        self::assertTrue($nav['notifications']);
        self::assertTrue($nav['search']);
        self::assertNotContains('Hesabım', array_column($nav['items'], 'label'));
        self::assertNotContains('Ana sayfa', array_column($nav['items'], 'label'));
    }

    public function testNotificationRoutesMarkNotificationsItem(): void
    {
        $nav = $this->builder('app_notifications')->build('student');

        self::assertSame(['notifications'], $this->currentIds($nav['items']));
        self::assertTrue($nav['notifications_current']);
    }

    public function testUnknownRoleIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->builder('app_home')->build('admin');
    }

    private function builder(string $route): PanelNavBuilder
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn (string $name): string => '/r/'.$name);
        $request = new Request();
        $request->attributes->set('_route', $route);
        $stack = new RequestStack();
        $stack->push($request);

        return new PanelNavBuilder($urls, $stack);
    }

    /**
     * @param list<array{id: string, current: bool}> $items
     *
     * @return list<string>
     */
    private function currentIds(array $items): array
    {
        return array_values(array_map(
            static fn (array $item): string => $item['id'],
            array_filter($items, static fn (array $item): bool => $item['current']),
        ));
    }
}
