<?php

namespace App\Http\Requests;

/** AlertBulkRequest: AlertUpdateRequest + { ids } */
class AlertBulkRequest extends AlertUpdateRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['required', 'string', 'max:40'],
        ]);
    }
}
