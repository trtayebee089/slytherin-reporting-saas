<?php

namespace App\Http\Requests\Targets;

use App\Enums\TargetMetric;
use App\Http\Requests\ClientScopedRequest;
use Illuminate\Validation\Rule;

/** POST /targets/plans/{id}/notes?client=… { body, period?, metric? } */
class TargetNoteRequest extends ClientScopedRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'body' => ['required', 'string', 'max:2000'],
            'period' => ['nullable', 'integer', 'between:1,6'],
            'metric' => ['nullable', 'string', Rule::in(array_map(fn (TargetMetric $m) => $m->value, TargetMetric::visibleTo($this->user())))],
        ]);
    }
}
