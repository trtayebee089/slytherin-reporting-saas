<?php

namespace App\Http\Requests\Targets;

use Illuminate\Validation\Rule;

/**
 * PUT /targets/forecasts?client=… { marketplace, month, parents: [{ parent, base, salesGrowth,
 * adGrowth, manualSales?, manualAdSpend? }] }. base = none removes the parent's forecast.
 * Growth is a fraction (0.15 = +15 %), from −90 % to +500 %.
 */
class UpdateParentForecastsRequest extends TargetScopeRequest
{
    protected function extraRules(): array
    {
        return [
            'month' => ['required', 'string', self::MONTH],
            'parents' => ['required', 'array', 'min:1', 'max:1000'],
            'parents.*.parent' => ['required', 'string', 'max:10', 'distinct'],
            'parents.*.base' => ['required', Rule::in(['ly', 'previous', 'manual', 'none'])],
            'parents.*.salesGrowth' => ['nullable', 'numeric', 'between:-0.9,5'],
            'parents.*.adGrowth' => ['nullable', 'numeric', 'between:-0.9,5'],
            'parents.*.manualSales' => ['nullable', 'required_if:parents.*.base,manual', 'numeric', 'min:0', 'max:100000000'],
            'parents.*.manualAdSpend' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function rows(): array
    {
        return array_values($this->validated('parents'));
    }
}
