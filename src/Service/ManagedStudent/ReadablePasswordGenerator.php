<?php

declare(strict_types=1);

namespace App\Service\ManagedStudent;

/**
 * Easy-to-read passwords for young students (Görev 82), e.g. "kedi-47-masa".
 *
 * Words contain no "l" or "o" and digits are 2–9, so 0/O and 1/l/I never appear.
 * Sign-in throttling and lockout apply as for every other account.
 */
final class ReadablePasswordGenerator
{
    private const WORDS = [
        'kedi', 'masa', 'deve', 'ceviz', 'fare', 'kaz', 'ayva', 'bahar', 'deniz', 'dere',
        'kar', 'yaz', 'kitap', 'gemi', 'tren', 'araba', 'sepet', 'kek', 'armut', 'muz',
        'nar', 'kiraz', 'papatya', 'bere', 'yaprak', 'ayna', 'saat', 'zebra', 'panda', 'tavsan',
        'kuzu', 'keci', 'ari', 'ruzgar', 'yagmur', 'gunes', 'kapi', 'pasta', 'mavi', 'kirpi',
        'kirmizi', 'sari', 'beyaz', 'tavuk', 'zurafa', 'semsiye', 'tepe', 'agac',
    ];

    public function generate(): string
    {
        $words = self::WORDS;
        $first = $words[random_int(0, \count($words) - 1)];
        do {
            $second = $words[random_int(0, \count($words) - 1)];
        } while ($second === $first);

        return $first.'-'.random_int(2, 9).random_int(2, 9).'-'.$second;
    }
}
