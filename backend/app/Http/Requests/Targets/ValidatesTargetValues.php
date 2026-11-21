<?php

namespace App\Http\Requests\Targets;

use App\Enums\TargetMetric;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Rules for a `targets` list of {period, metric, value}. Money and counts are non-negative (net
 * profit may be a planned loss); ratios are fractions above 0 and at most 10 (1000 %). A null
 * value removes a target. Net profit is only accepted from users with profit.view.
 */
trait ValidatesTargetValues
{
    /** @return array<string, mixed> */
    protected function targetRules(): array
    {
        return [
            'targets' => ['sometimes', 'array', 'max:120'],
            'targets.*' => ['array'],
            'targets.*.period' => ['required', 'integer', 'between:1,6'],
            'targets.*.metric' => ['required', 'string', Rule::in($this->visibleMetrics())],
            'targets.*.value' => ['present', 'nullable', 'numeric', 'between:-999999999999,999999999999'],
            'reason' => ['nullable', 'string', 'max:500'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }

    protected function checkTargetValues(Validator $v, int $periodCount): void
    {
        $seen = [];
        foreach ((array) $this->input('targets', []) as $i => $t) {
            $metric = TargetMetric::from($t['metric']);
            if ((int) $t['period'] > $periodCount) {
                $v->errors()->add("targets.$i.period", "This plan has $periodCount periods.");
            }
            $key = $t['period'].'|'.$t['metric'];
            if (isset($seen[$key])) {
                $v->errors()->add("targets.$i.metric", "Duplicate target for {$metric->label()} in period {$t['period']}.");
            }
            $seen[$key] = true;
            if ($t['value'] === null) {
                continue;
            }
            $value = (float) $t['value'];
            if ($metric->isRatio() && ($value <= 0 || $value > 10)) {
                $v->errors()->add("targets.$i.value", "{$metric->label()} target must be above 0% and at most 1000% (send 0.25 for 25%).");
            } elseif (! $metric->isRatio() && $value < 0 && ! $metric->allowsNegative()) {
                $v->errors()->add("targets.$i.value", "{$metric->label()} target cannot be negative.");
            }
        }
    }

    /** @return list<array{period: int, metric: string, value: float|null}> */
    public function targets(): array
    {
        return array_map(fn ($t) => [
            'period' => (int) $t['period'],
            'metric' => (string) $t['metric'],
            'value' => $t['value'] === null ? null : (float) $t['value'],
        ], array_values((array) $this->validated('targets', [])));
    }
}
