<?php

namespace App\Http\Requests;

/** { body } of PUT /workspace/notes/:marketplace. Plain text; the UI renders it as text. */
class MarketplaceNoteRequest extends ClientScopedRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'body' => ['present', 'nullable', 'string', 'max:10000'],
        ]);
    }
}
