<?php

namespace App\Http\Requests;

use App\Enums\Marketplace;
use Illuminate\Validation\Rule;

/** POST /data-feeder/cogs: one effective-dated unit cost */
class SaveCostRequest extends ClientScopedRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'asin' => ['required', 'string', 'regex:/^[A-Za-z0-9]{10}$/'],
            'marketplace' => ['present', 'nullable', Rule::in(Marketplace::codes())],
            'unitCost' => ['required', 'numeric', 'min:0', 'max:1000000', 'decimal:0,4'],
            'currency' => ['required', 'string', 'size:3'],
            'effectiveFrom' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            'supplierCost' => ['nullable', 'numeric', 'min:0', 'max:1000000', 'decimal:0,4'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'reference' => ['nullable', 'string', 'max:120'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
    }
}
