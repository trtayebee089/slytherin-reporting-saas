<?php

namespace App\Http\Requests\Targets;

/** GET /targets/plan and /targets/performance: ?client=…&marketplace=ALL|US…&month=YYYY-MM */
class TargetMonthRequest extends TargetScopeRequest
{
    public function validationData(): array
    {
        return $this->query();
    }

    protected function extraRules(): array
    {
        return ['month' => ['required', 'string', self::MONTH]];
    }
}
