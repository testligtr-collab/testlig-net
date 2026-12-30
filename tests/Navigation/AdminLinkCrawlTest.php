<?php

declare(strict_types=1);

namespace App\Tests\Navigation;

use App\RolePreview\DemoAccountProvisioner;
use App\RolePreview\RolePreviewRole;
use App\Tests\Support\CommerceScenario;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Crawls every in-app link reachable from the Super Admin panel (GET only) and fails on
 * server errors or dead links (404), so broken buttons and menu items are caught in CI.
 */
final class AdminLinkCrawlTest extends WebTestCase
{
    private const MAX_PAGES = 600;

    public function testSuperAdminPanelHasNoBrokenLinks(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $client->loginUser((new CommerceScenario(static::getContainer(), $em))->superAdmin('crawl_sa_'.bin2hex(random_bytes(3)).'@example.com'));

        $problems = $this->crawl($client, '/yonetim', ['/yonetim']);
        self::assertSame([], $problems, "Broken admin links:\n".implode("\n", $problems));
    }

    /**
     * Panels of the other roles, using the ready-made demo accounts (student with grade and school,
     * parent linked to it, teacher with a finished profile).
     */
    public function testRolePanelsHaveNoBrokenLinks(): void
    {
        $client = static::createClient();
        $demos = static::getContainer()->get(DemoAccountProvisioner::class);
        self::assertInstanceOf(DemoAccountProvisioner::class, $demos);
        $problems = [];
        foreach ([
            [RolePreviewRole::Student, '/ogrenci', ['/ogrenci', '/hesabim', '/bildirimler', '/destek']],
            [RolePreviewRole::Parent, '/veli', ['/veli', '/hesabim', '/bildirimler', '/destek']],
            [RolePreviewRole::Teacher, '/ogretmen/profil', ['/ogretmen', '/hesabim', '/bildirimler', '/destek', '/calisma-alani']],
            [RolePreviewRole::ExpertTeacher, '/calisma-alani', ['/calisma-alani', '/ogretmen', '/hesabim']],
            [RolePreviewRole::HeadTeacher, '/calisma-alani', ['/calisma-alani', '/ogretmen', '/hesabim']],
        ] as [$role, $start, $prefixes]) {
            $client->loginUser($demos->ensure($role, '127.0.0.1'));
            $problems = [...$problems, ...$this->crawl($client, $start, $prefixes)];
        }
        self::assertSame([], $problems, "Broken panel links:\n".implode("\n", $problems));
    }

    /**
     * @param list<string> $prefixes
     *
     * @return list<string>
     */
    private function crawl(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client, string $start, array $prefixes): array
    {
        $queue = [$start];
        /** @var array<string, string> $from */
        $from = [$start => 'start'];
        $problems = [];
        $visited = 0;
        while ([] !== $queue && $visited < self::MAX_PAGES) {
            $url = (string) array_shift($queue);
            ++$visited;
            $client->request('GET', $url);
            $response = $client->getResponse();
            $status = $response->getStatusCode();
            if ($status >= 500 || 404 === $status) {
                $problems[] = $status.' '.$url.' (link on '.$from[$url].')';
                continue;
            }
            if ($status >= 300 || !str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
                continue;
            }
            foreach ($client->getCrawler()->filter('a[href]') as $a) {
                if (!$a instanceof \DOMElement) {
                    continue;
                }
                $href = $a->getAttribute('href');
                if ([] === array_filter($prefixes, static fn (string $p): bool => str_starts_with($href, $p))) {
                    continue;
                }
                $path = explode('#', $href, 2)[0];
                if ('' === $path || 1 === preg_match('~\.(xlsx|csv|pdf|zip)(\?|$)|/indir\b|_rol_onizleme~', $path)) {
                    continue;
                }
                if (!isset($from[$path])) {
                    $from[$path] = $url;
                    $queue[] = $path;
                }
            }
        }

        return $problems;
    }
}
