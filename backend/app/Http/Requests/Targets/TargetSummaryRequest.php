<?php

namespace App\Http\Requests\Targets;

/** GET /targets/summary: ?client=…&marketplace=…&year=YYYY */
class TargetSummaryRequest extends TargetScopeRequest
{
    public function validationData(): array
    {
        return $this->query();
    }

    protected function extraRules(): array
    {
        return ['year' => ['required', 'integer', 'between:2000,2099']];
    }
}
