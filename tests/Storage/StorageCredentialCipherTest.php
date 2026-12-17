<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Storage\StorageCredentialCipher;
use PHPUnit\Framework\TestCase;

final class StorageCredentialCipherTest extends TestCase
{
    public function testRoundTripAndDifferentSecretCannotDecrypt(): void
    {
        $cipher = new StorageCredentialCipher('unit-secret-a');
        $payload = $cipher->encrypt('canary-secret-ab12');

        self::assertStringNotContainsString('canary-secret-ab12', $payload);
        self::assertSame('canary-secret-ab12', $cipher->decrypt($payload));
        self::assertSame('ab12', $cipher->last4('canary-secret-ab12'));
        self::assertNull((new StorageCredentialCipher('unit-secret-b'))->decrypt($payload));
    }
}
