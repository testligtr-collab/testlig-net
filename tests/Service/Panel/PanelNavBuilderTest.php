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
    public function testStudentKeepsHeaderLabelsAndMarksTheCurrentRoute(): void
    {
        $nav = $this->builder('app_student_test_solve')->build('student');

        self::assertSame(
            ['Panel', 'Dersler', 'Testler', 'Ödevlerim', 'Soru-Cevap', 'Geçmişim', 'Profil', 'Hesabım'],
            array_column($nav['items'], 'label'),
        );
        self::assertSame(['tests'], $this->currentIds($nav['items']));
        self::assertSame(['Panel', 'Dersler', 'Testler', 'Ödevlerim', 'Soru-Cevap'], array_column($nav['primary'], 'label'));
        self::assertSame(['Geçmişim', 'Profil', 'Hesabım'], array_column($nav['more'], 'label'));
        self::assertSame('student-mobile-nav', $nav['drawer_id']);
        self::assertSame('/r/app_student_dashboard', $nav['brand_href']);
        self::assertTrue($nav['notifications']);
        self::assertNotContains('Çocuklarım', array_column($nav['items'], 'label'));
        self::assertNotContains('Ödemeler', array_column($nav['items'], 'label'));
    }

    public function testParentPrimaryTabsFollowTheMobileOrder(): void
    {
        $nav = $this->builder('app_parent_child')->build('parent');

        self::assertSame(['Panel', 'Çocuklarım', 'Test sonuçları', 'Hesabım'], array_column($nav['items'], 'label'));
        self::assertSame(['Panel', 'Test sonuçları', 'Çocuklarım', 'Hesabım'], array_column($nav['primary'], 'label'));
        self::assertSame(['children'], $this->currentIds($nav['items']));
        self::assertSame('parent-mobile-nav', $nav['drawer_id']);
    }

    public function testTeacherMatchesRoutePrefixesAndKeepsWorkspaceBrand(): void
    {
        $nav = $this->builder('app_teacher_homework_show')->build('teacher');

        self::assertSame(
            ['Çalışma alanı', 'İçerikler', 'Sorular', 'Testler', 'Sınıflarım', 'Ödevlerim', 'Mesleki profil', 'Hesabım', 'Ana sayfa'],
            array_column($nav['items'], 'label'),
        );
        self::assertSame(['homeworks'], $this->currentIds($nav['items']));
        self::assertSame(['Çalışma alanı', 'Sınıflarım', 'Ödevlerim', 'İçerikler', 'Sorular'], array_column($nav['primary'], 'label'));
        self::assertSame('/r/app_workspace_dashboard', $nav['brand_href']);
        self::assertSame('teacher-mobile-nav', $nav['drawer_id']);
    }

    public function testInstitutionUsesTheControllerSelectedItem(): void
    {
        $nav = $this->builder('app_institution_teacher_invite')->build('institution', 'teachers');

        self::assertSame(['teachers'], $this->currentIds($nav['items']));
        self::assertSame(['Genel bakış', 'Öğretmenler', 'Öğrenciler', 'Sınıflar', 'Testler'], array_column($nav['primary'], 'label'));
        self::assertSame(['Hesabım', 'Ana sayfa'], array_column($nav['more'], 'label'));
        self::assertFalse($nav['notifications']);
    }

    public function testNotificationRoutesDoNotMarkANavItem(): void
    {
        $nav = $this->builder('app_notifications')->build('student');

        self::assertSame([], $this->currentIds($nav['items']));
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
