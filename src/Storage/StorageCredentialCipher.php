<?php

declare(strict_types=1);

namespace App\Storage;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * libsodium secretbox for storage credentials. The key is HKDF-derived from APP_SECRET.
 * Ciphertext is safe to cache. Plaintext exists only in memory at use time.
 */
final class StorageCredentialCipher
{
    public const CONTEXT = 'testlig/storage-credentials/v1';

    public function __construct(
        #[Autowire('%kernel.secret%')]
        private readonly string $appSecret,
    ) {
    }

    public function encrypt(string $plaintext): string
    {
        $key = $this->key();
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        try {
            $cipher = sodium_crypto_secretbox($plaintext, $nonce, $key);
        } finally {
            sodium_memzero($key);
        }

        return base64_encode($nonce.$cipher);
    }

    public function decrypt(string $payload): ?string
    {
        $raw = base64_decode($payload, true);
        if (!\is_string($raw) || \strlen($raw) < \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + \SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }

        $nonce = substr($raw, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $key = $this->key();
        try {
            $plain = sodium_crypto_secretbox_open($cipher, $nonce, $key);
        } catch (\Throwable) {
            return null;
        } finally {
            sodium_memzero($key);
        }

        return \is_string($plain) ? $plain : null;
    }

    public function last4(string $secret): string
    {
        $length = \strlen($secret);

        return $length <= 4 ? $secret : substr($secret, -4);
    }

    private function key(): string
    {
        return hash_hkdf('sha256', $this->appSecret, \SODIUM_CRYPTO_SECRETBOX_KEYBYTES, self::CONTEXT);
    }
}
