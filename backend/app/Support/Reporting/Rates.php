<?php

namespace App\Support\Reporting;

use Illuminate\Support\Facades\DB;

/** Fixed marketplace → USD rates from the marketplaces table, loaded once per request. */
final class Rates
{
    /** @var array<string, float>|null */
    private static ?array $rates = null;

    public static function usd(string $mp): float
    {
        self::$rates ??= DB::table('marketplaces')->pluck('usd_rate', 'code')->map(fn ($r) => (float) $r)->all();

        return self::$rates[$mp] ?? 1.0;
    }

    public static function flush(): void
    {
        self::$rates = null;
    }
}
