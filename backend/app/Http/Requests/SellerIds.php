<?php

namespace App\Http\Requests;

/** Shared validation for Amazon seller IDs (merchant tokens such as A1B2C3D4E5F6G7) */
final class SellerIds
{
    public const RULE = ['nullable', 'string', 'regex:/^A[A-Z0-9]{7,19}$/'];

    public const MESSAGES = ['sellerIds.*.regex' => 'A seller ID starts with "A" followed by 7–19 letters or digits (Seller Central › Settings › Account Info › Merchant Token).'];

    /** Trim and upper-case; blank means "no seller ID" */
    public static function normalize(array $ids): array
    {
        return array_map(fn ($v) => is_string($v) && trim($v) !== '' ? strtoupper(trim($v)) : (is_string($v) ? null : $v), $ids);
    }
}
