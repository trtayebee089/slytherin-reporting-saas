<?php

namespace App\Http\Requests\Targets;

/** POST /targets/plans/copy?client=… { marketplace, month, prorate? } (month is the destination) */
class CopyTargetsRequest extends TargetScopeRequest
{
    protected function extraRules(): array
    {
        return [
            'month' => ['required', 'string', self::MONTH],
            'prorate' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array{marketplace: string, month: string, prorate: bool} */
    public function payload(): array
    {
        return [
            'marketplace' => $this->marketplace(),
            'month' => (string) $this->validated('month'),
            'prorate' => (bool) $this->validated('prorate', false),
        ];
    }
}
