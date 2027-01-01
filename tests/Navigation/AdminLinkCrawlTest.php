<?php

declare(strict_types=1);

namespace App\Tests\Navigation;

use App\RolePreview\DemoAccountProvisioner;
use App\RolePreview\RolePreviewRole;
use App\Tests\Support\CommerceScenario;
use App\Tests\Support\DemoAccountCleanup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Crawls every in-app link reachable from the Super Admin panel (GET only) and fails on
 * server errors or dead links (404), so broken buttons and menu items are caught in CI.
 */
final class AdminLinkCrawlTest extends WebTestCase
{
    private const MAX_PAGES = 1500;

    protected function tearDown(): void
    {
        if (static::$booted) {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            if ($em instanceof EntityManagerInterface) {
                DemoAccountCleanup::release($em->getConnection());
            }
        }
        parent::tearDown();
    }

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
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $sa = (new CommerceScenario(static::getContainer(), $em))->superAdmin('crawl_roles_'.bin2hex(random_bytes(3)).'@example.com');
        foreach ([
            [RolePreviewRole::Student, '/ogrenci', ['/ogrenci', '/hesabim', '/bildirimler', '/destek']],
            [RolePreviewRole::Parent, '/veli', ['/veli', '/hesabim', '/bildirimler', '/destek']],
            [RolePreviewRole::Teacher, '/ogretmen/profil', ['/ogretmen', '/hesabim', '/bildirimler', '/destek', '/calisma-alani']],
            [RolePreviewRole::ExpertTeacher, '/calisma-alani', ['/calisma-alani', '/ogretmen', '/hesabim', '/yonetim']],
            [RolePreviewRole::HeadTeacher, '/calisma-alani', ['/calisma-alani', '/ogretmen', '/hesabim', '/yonetim']],
            [RolePreviewRole::Moderator, '/calisma-alani', ['/calisma-alani', '/yonetim', '/hesabim']],
            [RolePreviewRole::Institution, '/kurum', ['/kurum', '/hesabim', '/bildirimler', '/destek']],
        ] as [$role, $start, $prefixes]) {
            $client->loginUser($demos->ensure($role, '127.0.0.1', $sa));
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
        /** @var array<string, string> $forms */
        $forms = [];
        /** @var array<string, string> $dataUrls */
        $dataUrls = [];
        /** @var array<string, int> $shapes */
        $shapes = [];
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
            if ($status >= 300 && $status < 400) {
                $location = (string) parse_url((string) $response->headers->get('Location'), \PHP_URL_PATH);
                if ('' !== $location && !isset($from[$location]) && [] !== array_filter($prefixes, static fn (string $p): bool => str_starts_with($location, $p))) {
                    $from[$location] = $url.' (redirect)';
                    $queue[] = $location;
                }
                continue;
            }
            if (!str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
                continue;
            }
            // Data connections inside the page: form targets and URLs handed to JavaScript.
            foreach ($client->getCrawler()->filter('form[action]') as $form) {
                if ($form instanceof \DOMElement) {
                    $action = $form->getAttribute('action');
                    if (str_starts_with($action, '/')) {
                        $forms[strtoupper($form->getAttribute('method') ?: 'GET').' '.explode('?', explode('#', $action, 2)[0], 2)[0]] = $url;
                    }
                }
            }
            foreach ($client->getCrawler()->filter('*') as $el) {
                if (!$el instanceof \DOMElement || !$el->hasAttributes()) {
                    continue;
                }
                foreach ($el->attributes as $attr) {
                    $name = $attr->nodeName;
                    $value = (string) $attr->nodeValue;
                    if (str_starts_with($name, 'data-') && 1 === preg_match('~-url(-value)?$~', $name) && str_starts_with($value, '/') && !str_starts_with($value, '//')) {
                        $dataUrls[explode('#', $value, 2)[0]] ??= $url.' ['.$name.']';
                    }
                }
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
                // Same kind of detail page (only the id differs): three samples are enough.
                $shape = (string) preg_replace('~/([0-9a-fA-F-]{20,36}|\d+)(?=/|$|\?)~', '/{id}', explode('?', $path, 2)[0]);
                if (!isset($from[$path]) && ($shapes[$shape] ?? 0) < 3) {
                    $shapes[$shape] = ($shapes[$shape] ?? 0) + 1;
                    $from[$path] = $url;
                    $queue[] = $path;
                }
            }
        }

        // Every form must post to an existing route that accepts its method.
        $router = static::getContainer()->get('router');
        \assert($router instanceof \Symfony\Component\Routing\RouterInterface);
        foreach ($forms as $key => $page) {
            [$method, $path] = explode(' ', $key, 2);
            $context = (clone $router->getContext())->setMethod($method);
            $matcher = new \Symfony\Component\Routing\Matcher\UrlMatcher($router->getRouteCollection(), $context);
            try {
                $matcher->match($path);
            } catch (\Symfony\Component\Routing\Exception\ExceptionInterface $e) {
                $problems[] = 'FORM '.$method.' '.$path.' has no route (form on '.$page.')';
            }
        }

        // URLs given to JavaScript (search boxes, previews, cascades) must answer.
        foreach ($dataUrls as $dataUrl => $page) {
            $separator = str_contains($dataUrl, '?') ? '&' : '?';
            $client->request('GET', $dataUrl.$separator.'q=ank', [], [], ['HTTP_ACCEPT' => 'application/json, text/html']);
            $status = $client->getResponse()->getStatusCode();
            if ($status >= 500 || 404 === $status) {
                $problems[] = 'DATA '.$status.' '.$dataUrl.' (used on '.$page.')';
            }
        }

        return $problems;
    }
}
