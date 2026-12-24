<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Normalizes usernames of institution-managed student accounts (Görev 82).
 *
 * Lower case ASCII only: Turkish letters are transliterated (ç→c, ğ→g, ı→i, ö→o, ş→s, ü→u),
 * spaces become dots and any other character is dropped.
 */
final class UsernameNormalizer
{
    public const MIN_LENGTH = 3;
    public const MAX_LENGTH = 64;

    private const TRANSLITERATION = [
        'ç' => 'c', 'Ç' => 'c', 'ğ' => 'g', 'Ğ' => 'g', 'ı' => 'i', 'I' => 'i', 'İ' => 'i',
        'ö' => 'o', 'Ö' => 'o', 'ş' => 's', 'Ş' => 's', 'ü' => 'u', 'Ü' => 'u',
        'â' => 'a', 'Â' => 'a', 'î' => 'i', 'Î' => 'i', 'û' => 'u', 'Û' => 'u',
    ];

    /**
     * Turns free text (a name, a school number) into a username fragment. May return ''.
     */
    public function slug(string $value): string
    {
        $value = strtr(trim($value), self::TRANSLITERATION);
        $value = mb_strtolower($value, 'UTF-8');
        $value = (string) preg_replace('/\s+/u', '.', $value);
        $value = (string) preg_replace('/[^a-z0-9._-]/', '', $value);
        $value = (string) preg_replace('/([._-])[._-]+/', '$1', $value);

        return trim($value, '._-');
    }

    /**
     * Normalizes a username typed at login or chosen at creation.
     *
     * @throws \InvalidArgumentException when the result is not a valid username
     */
    public function normalize(string $username): string
    {
        $normalized = $this->slug($username);
        if (!$this->isValid($normalized)) {
            throw new \InvalidArgumentException('Username is invalid.');
        }

        return $normalized;
    }

    public function isValid(string $normalized): bool
    {
        $length = \strlen($normalized);

        return $length >= self::MIN_LENGTH
            && $length <= self::MAX_LENGTH
            && 1 === preg_match('/^[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?$/', $normalized);
    }
}
