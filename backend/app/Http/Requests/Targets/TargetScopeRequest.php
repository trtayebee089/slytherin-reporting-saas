<?php

namespace App\Http\Requests\Targets;

use App\Enums\TargetMetric;
use App\Http\Requests\ClientScopedRequest;
use Illuminate\Validation\Validator;

/**
 * Base of the Target Planner requests: ?client=… plus a marketplace scope that must be ALL or a
 * marketplace the client sells in (strict, unlike the reports' silent fallback to ALL, because
 * targets are stored per scope).
 */
class TargetScopeRequest extends ClientScopedRequest
{
    public const MONTH = 'regex:/^(20[0-9]{2})-(0[1-9]|1[0-2])$/';

    protected function prepareForValidation(): void
    {
        foreach ([$this->query, $this->json()] as $bag) {
            if (is_string($bag->get('marketplace'))) {
                $bag->set('marketplace', strtoupper($bag->get('marketplace')));
            }
        }
    }

    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'marketplace' => ['required', 'string', 'max:3'],
        ], $this->extraRules());
    }

    /** @return array<string, mixed> */
    protected function extraRules(): array
    {
        return [];
    }

    public function after(): array
    {
        return [
            function (Validator $v) {
                if ($v->errors()->isNotEmpty()) {
                    return;
                }
                $mp = (string) $this->input('marketplace', $this->query('marketplace'));
                if ($mp !== 'ALL' && ! in_array($mp, $this->client()->marketplaceCodes(), true)) {
                    $v->errors()->add('marketplace', 'This client does not sell in '.$mp.'.');

                    return;
                }
                $this->afterScope($v);
            },
        ];
    }

    protected function afterScope(Validator $v): void {}

    public function marketplace(): string
    {
        return (string) $this->validated('marketplace');
    }

    /** @return array{0: int, 1: int} [year, month] */
    public function yearMonth(): array
    {
        [$y, $m] = explode('-', (string) $this->validated('month'));

        return [(int) $y, (int) $m];
    }

    /** @return list<string> metric keys the user may see and plan */
    public function visibleMetrics(): array
    {
        return array_map(fn (TargetMetric $m) => $m->value, TargetMetric::visibleTo($this->user()));
    }
}
