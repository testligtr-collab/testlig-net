<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\UsernameNormalizer;
use PHPUnit\Framework\TestCase;

final class UsernameNormalizerTest extends TestCase
{
    public function testTurkishLettersAreTransliteratedAndLowered(): void
    {
        $n = new UsernameNormalizer();

        self::assertSame('cagri.ozturk', $n->slug('Çağrı Öztürk'));
        self::assertSame('ilkay.sisli.47', $n->normalize('İlkay  Şişli 47'));
        self::assertSame('ayse.yilmaz.101', $n->normalize('  Ayşe.YILMAZ.101 '));
    }

    public function testInvalidUsernamesAreRejected(): void
    {
        $n = new UsernameNormalizer();

        self::assertFalse($n->isValid('ab'));
        self::assertFalse($n->isValid('.abc'));
        self::assertFalse($n->isValid(str_repeat('a', 65)));
        self::assertSame('abc.def', $n->slug('abc..--def'));

        $this->expectException(\InvalidArgumentException::class);
        $n->normalize('!!');
    }
}
