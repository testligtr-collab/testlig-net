<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\LenientInt;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;

final class LenientIntTest extends TestCase
{
    public function testEmptyOrInvalidValuesFallBackToDefaultInsteadOfBadRequest(): void
    {
        $bag = new InputBag(['empty' => '', 'text' => 'abc', 'ok' => ' 7 ', 'neg' => '-3', 'float' => '2.5']);
        self::assertSame(30, LenientInt::get($bag, 'empty', 30));
        self::assertSame(1, LenientInt::get($bag, 'text', 1));
        self::assertSame(7, LenientInt::get($bag, 'ok'));
        self::assertSame(-3, LenientInt::get($bag, 'neg'));
        self::assertSame(0, LenientInt::get($bag, 'float'));
        self::assertSame(5, LenientInt::get($bag, 'missing', 5));
    }
}
