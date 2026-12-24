<?php

declare(strict_types=1);

namespace App\Enum;

enum TigiChannel: string
{
    case Site = 'site';
    case Whatsapp = 'whatsapp';
    case Both = 'ikisi';

    public function label(): string
    {
        return match ($this) {
            self::Site => 'Site',
            self::Whatsapp => 'WhatsApp',
            self::Both => 'Site ve WhatsApp',
        };
    }
}
