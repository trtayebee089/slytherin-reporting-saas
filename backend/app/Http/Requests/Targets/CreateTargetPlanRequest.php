<?php

namespace App\Http\Requests\Targets;

use App\Support\Targets\PeriodSchedule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

/** POST /targets/plans?client=… { marketplace, month, periodEndDays?, notes?, targets?, reason? } */
class CreateTargetPlanRequest extends TargetScopeRequest
{
    use ValidatesTargetValues;

    protected function extraRules(): array
    {
        return array_merge([
            'month' => ['required', 'string', self::MONTH],
            'periodEndDays' => ['sometimes', 'nullable', 'array', 'min:1', 'max:5'],
            'periodEndDays.*' => ['integer', 'between:1,27'],
        ], $this->targetRules());
    }

    protected function afterScope(Validator $v): void
    {
        // Raw input: validated() inside an after hook would re-run the validator
        $ends = $this->input('periodEndDays');
        if ($ends !== null) {
            try {
                PeriodSchedule::assertValid(array_map('intval', $ends));
            } catch (InvalidArgumentException $e) {
                $v->errors()->add('periodEndDays', $e->getMessage());

                return;
            }
        }
        $this->checkTargetValues($v, count($ends ?? PeriodSchedule::defaultEndDays()) + 1);
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $ends = $this->validated('periodEndDays');

        return [
            'marketplace' => $this->marketplace(),
            'month' => (string) $this->validated('month'),
            'periodEndDays' => $ends !== null ? array_map('intval', $ends) : null,
            'notes' => $this->validated('notes'),
            'targets' => $this->targets(),
            'reason' => $this->validated('reason'),
        ];
    }
}
