<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

/** TaskUpdateRequest: { status?, order?, assignee? } */
class TaskUpdateRequest extends ClientScopedRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'status' => ['sometimes', Rule::in(['todo', 'in_progress', 'done'])],
            'order' => ['sometimes', 'numeric', 'between:-1000000000,1000000000'],
            'assignee' => ['sometimes', 'string', 'min:1', 'max:120'],
        ]);
    }

    public function patch(): array
    {
        return array_intersect_key($this->validated(), array_flip(['status', 'order', 'assignee']));
    }
}
