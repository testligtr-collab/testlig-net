<?php

declare(strict_types=1);

namespace App\Tests\Tigi;

use App\Tigi\TigiRouteAllowlist;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TigiRouteAllowlistTest extends KernelTestCase
{
    public function testCommittedSeedRoutesExistAndUnknownRoutesAreRejected(): void
    {
        self::bootKernel();
        $allowlist = static::getContainer()->get(TigiRouteAllowlist::class);
        self::assertInstanceOf(TigiRouteAllowlist::class, $allowlist);

        self::assertSame([], $allowlist->missingFromRouter());
        self::assertTrue($allowlist->allows('app_login'));
        self::assertFalse($allowlist->allows('https://example.com'));
        self::assertFalse($allowlist->allows('app_home'));
    }
}
