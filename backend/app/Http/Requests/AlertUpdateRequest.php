<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

/** AlertUpdateRequest: { status?, owner?, read?, snoozedUntil? } plus ?client */
class AlertUpdateRequest extends ClientScopedRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'status' => ['sometimes', Rule::in(['open', 'snoozed', 'resolved'])],
            'owner' => ['sometimes', 'nullable', 'string', 'max:120'],
            'read' => ['sometimes', 'boolean'],
            'snoozedUntil' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);
    }

    /** @return array<string, mixed> only the AlertUpdateRequest fields that were sent */
    public function patch(): array
    {
        return array_intersect_key($this->validated(), array_flip(['status', 'owner', 'read', 'snoozedUntil']));
    }
}
