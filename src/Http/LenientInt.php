<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\InputBag;

/**
 * Form alanından tam sayı okur; alan boş ya da sayı değilse varsayılanı döner.
 *
 * ParameterBag::getInt() boş ya da geçersiz değerde BadRequestHttpException (400) atar; kullanıcı bir sayı
 * alanını boş bırakıp gönderdiğinde form hatası yerine hata sayfası görünüyordu.
 */
final class LenientInt
{
    /**
     * @param InputBag<*> $bag
     */
    public static function get(InputBag $bag, string $key, int $default = 0): int
    {
        $raw = $bag->all()[$key] ?? null;
        if (\is_int($raw)) {
            return $raw;
        }
        if (!\is_string($raw)) {
            return $default;
        }
        $value = filter_var(trim($raw), \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE);

        return \is_int($value) ? $value : $default;
    }
}
