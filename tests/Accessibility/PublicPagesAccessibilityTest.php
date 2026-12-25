<?php

declare(strict_types=1);

namespace App\Tests\Accessibility;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * X06 erişilebilirlik: basic WCAG checks on the public pages, run on every CI build.
 * Not a full audit (no colour contrast or keyboard flow); it catches the mistakes that slip in
 * most often: missing page language, missing or extra main heading, images without alt text,
 * form fields without a label, links and buttons without a name, duplicate ids.
 */
final class PublicPagesAccessibilityTest extends WebTestCase
{
    private const PAGES = ['/', '/dersler', '/giris', '/kayit', '/sifremi-unuttum', '/haberler', '/blog', '/soru-cevap', '/gizlilik', '/kullanim-kosullari'];

    public function testPublicPagesPassTheBasicChecks(): void
    {
        $client = static::createClient();
        $problems = [];
        foreach (self::PAGES as $path) {
            $crawler = $client->request('GET', $path);
            $status = $client->getResponse()->getStatusCode();
            if ($status >= 300) {
                $problems[] = $path.': HTTP '.$status;
                continue;
            }
            foreach ($this->problems($crawler) as $problem) {
                $problems[] = $path.': '.$problem;
            }
        }

        self::assertSame([], $problems);
    }

    public function testStudentPanelPagesPassTheBasicChecks(): void
    {
        $email = 'a11y-student-'.bin2hex(random_bytes(3)).'@example.com';
        self::bootKernel();
        $container = static::getContainer();
        $factory = $container->get(\App\Service\UserFactory::class);
        $lifecycle = $container->get(\App\Service\UserAccountLifecycle::class);
        $profiles = $container->get(\App\Service\StudentProfileManager::class);
        $em = $container->get(\Doctrine\ORM\EntityManagerInterface::class);
        self::assertInstanceOf(\App\Service\UserFactory::class, $factory);
        self::assertInstanceOf(\App\Service\UserAccountLifecycle::class, $lifecycle);
        self::assertInstanceOf(\App\Service\StudentProfileManager::class, $profiles);
        self::assertInstanceOf(\Doctrine\ORM\EntityManagerInterface::class, $em);
        $student = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Erisim', 'Ogrenci', \App\Enum\UserRole::Student);
        $lifecycle->markEmailVerifiedAndActivate($student);
        $dto = new \App\Dto\StudentProfileRequest();
        $dto->gradeLevel = \App\Enum\GradeLevel::Grade1;
        $profiles->completeOnboarding($student, $dto);
        \App\Tests\Support\SchoolListFixtures::assignStudentSchool($em, $student);
        self::ensureKernelShutdown();

        $client = static::createClient();
        $users = static::getContainer()->get(\App\Repository\UserRepository::class);
        self::assertInstanceOf(\App\Repository\UserRepository::class, $users);
        $user = $users->findOneBy(['email' => $email]);
        self::assertInstanceOf(\App\Entity\User::class, $user);
        $client->loginUser($user);
        $problems = [];
        foreach (['/ogrenci', '/ogrenci/dersler', '/ogrenci/testler', '/ogrenci/yanlislarim', '/ogrenci/eksik-konularim', '/bildirimler', '/hesabim', '/destek', '/destek/yeni'] as $path) {
            $crawler = $client->request('GET', $path);
            $status = $client->getResponse()->getStatusCode();
            if ($status >= 300) {
                $problems[] = $path.': HTTP '.$status;
                continue;
            }
            foreach ($this->problems($crawler) as $problem) {
                $problems[] = $path.': '.$problem;
            }
        }
        $em = static::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class);
        self::assertInstanceOf(\Doctrine\ORM\EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        foreach (['DELETE FROM user_notifications WHERE recipient_id IN (SELECT id FROM users WHERE email = ?)', 'DELETE FROM student_profiles WHERE user_id IN (SELECT id FROM users WHERE email = ?)', 'DELETE FROM security_audit_events WHERE actor_user_id IN (SELECT id FROM users WHERE email = ?) OR subject_user_id IN (SELECT id FROM users WHERE email = ?)', 'DELETE FROM users WHERE email = ?'] as $sql) {
            try {
                $connection->executeStatement($sql, array_fill(0, substr_count($sql, '?'), $email));
            } catch (\Throwable) {
            }
        }

        self::assertSame([], $problems);
    }

    /**
     * @return list<string>
     */
    private function problems(Crawler $page): array
    {
        $out = [];
        $lang = $page->filter('html')->attr('lang');
        if (null === $lang || '' === trim($lang)) {
            $out[] = '<html> has no lang';
        }
        $h1 = $page->filter('h1')->count();
        if (1 !== $h1) {
            $out[] = \sprintf('expected one <h1>, found %d', $h1);
        }
        $page->filter('img')->each(static function (Crawler $img) use (&$out): void {
            if (null === $img->attr('alt')) {
                $out[] = 'image without alt: '.($img->attr('src') ?? '?');
            }
        });
        $labelled = [];
        $page->filter('label[for]')->each(static function (Crawler $label) use (&$labelled): void {
            $labelled[(string) $label->attr('for')] = true;
        });
        $page->filter('input, select, textarea')->each(static function (Crawler $field) use (&$out, $labelled): void {
            $type = strtolower((string) $field->attr('type'));
            if (\in_array($type, ['hidden', 'submit', 'button', 'reset', 'image'], true)) {
                return;
            }
            $id = (string) $field->attr('id');
            $named = ('' !== $id && isset($labelled[$id]))
                || '' !== trim((string) $field->attr('aria-label'))
                || '' !== trim((string) $field->attr('aria-labelledby'))
                || '' !== trim((string) $field->attr('title'))
                || $field->ancestors()->filter('label')->count() > 0;
            if (!$named) {
                $out[] = 'form field without label: '.($field->attr('name') ?? $field->nodeName());
            }
        });
        $page->filter('a[href], button')->each(static function (Crawler $control) use (&$out): void {
            $name = trim(preg_replace('/\s+/u', ' ', $control->text('')) ?? '');
            $name .= trim((string) $control->attr('aria-label')).trim((string) $control->attr('aria-labelledby')).trim((string) $control->attr('title'));
            if ('' === $name && 0 === $control->filter('img[alt]:not([alt=""])')->count()) {
                $out[] = 'control without accessible name: '.$control->nodeName().' '.($control->attr('href') ?? $control->attr('class') ?? '');
            }
        });
        $ids = [];
        $page->filter('[id]')->each(static function (Crawler $node) use (&$ids): void {
            $id = (string) $node->attr('id');
            $ids[$id] = ($ids[$id] ?? 0) + 1;
        });
        foreach ($ids as $id => $count) {
            if ($count > 1) {
                $out[] = \sprintf('duplicate id "%s" (%d times)', $id, $count);
            }
        }

        return $out;
    }
}
