<?php

namespace App\Http\Requests\Targets;

/**
 * PUT /targets/feedback?client=… { marketplace, month, parent?, period?, body }: the signed-in
 * user's side (team or client) of one feedback slot. An empty body removes it.
 */
class TargetFeedbackRequest extends TargetScopeRequest
{
    protected function extraRules(): array
    {
        return [
            'month' => ['required', 'string', self::MONTH],
            'parent' => ['nullable', 'string', 'max:10'],
            'period' => ['nullable', 'integer', 'between:0,6'],
            'body' => ['present', 'nullable', 'string', 'max:5000'],
        ];
    }
}
