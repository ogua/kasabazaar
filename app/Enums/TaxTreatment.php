<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum TaxTreatment: string implements HasLabel
{
    case Personal = 'personal';
    case Commercial = 'commercial';
    case Exempt = 'exempt';

    public function getLabel(): string
    {
        return match ($this) {
            self::Personal => 'Personal / household effects',
            self::Commercial => 'Commercial goods (for sale)',
            self::Exempt => 'Exempt from tax',
        };
    }
}
