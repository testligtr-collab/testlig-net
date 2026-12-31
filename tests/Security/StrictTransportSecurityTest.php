<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\EventSubscriber\ResponseSecurityPolicySubscriber;
use App\Turnstile\TurnstilePolicy;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class StrictTransportSecurityTest extends KernelTestCase
{
    public function testHstsOnlyOnSecureProductionResponses(): void
    {
        self::bootKernel();
        $turnstile = self::getContainer()->get(TurnstilePolicy::class);
        self::assertInstanceOf(TurnstilePolicy::class, $turnstile);

        self::assertSame(ResponseSecurityPolicySubscriber::HSTS, $this->hsts('prod', 'https://testlig.net/', 'text/html; charset=UTF-8', $turnstile));
        self::assertSame(ResponseSecurityPolicySubscriber::HSTS, $this->hsts('prod', 'https://testlig.net/sitemap.xml', 'application/xml', $turnstile));
        self::assertNull($this->hsts('prod', 'http://testlig.net/', 'text/html; charset=UTF-8', $turnstile));
        self::assertNull($this->hsts('dev', 'https://localhost/', 'text/html; charset=UTF-8', $turnstile));
        self::assertStringNotContainsString('includeSubDomains', ResponseSecurityPolicySubscriber::HSTS);
    }

    private function hsts(string $env, string $uri, string $type, TurnstilePolicy $turnstile): ?string
    {
        $subscriber = new ResponseSecurityPolicySubscriber($env, $turnstile);
        $response = new Response('<html></html>', 200, ['Content-Type' => $type]);
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $event = new ResponseEvent($kernel, Request::create($uri), HttpKernelInterface::MAIN_REQUEST, $response);
        $subscriber->onResponse($event);

        return $response->headers->get('Strict-Transport-Security');
    }
}
