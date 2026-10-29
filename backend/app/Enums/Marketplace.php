<?php

namespace App\Enums;

enum Marketplace: string
{
    case US = 'US';
    case UK = 'UK';
    case CA = 'CA';
    case AU = 'AU';

    public function currency(): string
    {
        return match ($this) {
            self::US => 'USD',
            self::UK => 'GBP',
            self::CA => 'CAD',
            self::AU => 'AUD',
        };
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_map(fn (self $m) => $m->value, self::cases());
    }

    /** @return list<string> codes plus ALL, for filter parameters */
    public static function filterValues(): array
    {
        return [...self::codes(), 'ALL'];
    }
}
