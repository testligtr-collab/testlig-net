<?php

declare(strict_types=1);

namespace App\Tests\Turnstile;

use App\Turnstile\TurnstileOutageStore;
use App\Turnstile\TurnstileVerdict;
use App\Turnstile\TurnstileVerifier;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class TurnstileVerifierTest extends TestCase
{
    public function testSuccessRequiresMatchingActionAndHostname(): void
    {
        $verifier = $this->verifier(new MockHttpClient([
            new MockResponse(json_encode([
                'success' => true,
                'action' => 'register',
                'hostname' => 'testlig.net',
            ], \JSON_THROW_ON_ERROR)),
        ]));

        self::assertSame(
            TurnstileVerdict::Accepted,
            $verifier->verify('secret', 'token', '203.0.113.10', 'register', ['testlig.net', 'www.testlig.net']),
        );
    }

    public function testFailedSuccessIsRejected(): void
    {
        $verifier = $this->verifier(new MockHttpClient([
            new MockResponse(json_encode(['success' => false, 'error-codes' => ['invalid-input-response']], \JSON_THROW_ON_ERROR)),
        ]));

        self::assertSame(
            TurnstileVerdict::Rejected,
            $verifier->verify('secret', 'token', '203.0.113.10', 'register', ['testlig.net']),
        );
    }

    public function testTimeoutIsUnavailableAndDoesNotPass(): void
    {
        $outages = new TurnstileOutageStore(new ArrayAdapter());
        $verifier = new TurnstileVerifier(
            new MockHttpClient(static function (): MockResponse {
                throw new TransportException('timeout');
            }),
            new NullLogger(),
            $outages,
        );

        self::assertSame(
            TurnstileVerdict::Unavailable,
            $verifier->verify('secret', 'token', '203.0.113.10', 'register', ['testlig.net']),
        );
        self::assertTrue($outages->isUnavailable());
    }

    public function testDummyTokenDistinguishesAValidSecret(): void
    {
        $valid = $this->verifier(new MockHttpClient([
            new MockResponse(json_encode(['success' => false, 'error-codes' => ['invalid-input-response']], \JSON_THROW_ON_ERROR)),
        ]));
        $invalid = $this->verifier(new MockHttpClient([
            new MockResponse(json_encode(['success' => false, 'error-codes' => ['invalid-input-secret']], \JSON_THROW_ON_ERROR)),
        ]));

        self::assertTrue($valid->secretLooksValid('good-secret'));
        self::assertFalse($invalid->secretLooksValid('bad-secret'));
    }

    private function verifier(MockHttpClient $client): TurnstileVerifier
    {
        return new TurnstileVerifier($client, new NullLogger(), new TurnstileOutageStore(new ArrayAdapter()));
    }
}
