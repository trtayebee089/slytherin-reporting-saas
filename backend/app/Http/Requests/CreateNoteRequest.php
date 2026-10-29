<?php

namespace App\Http\Requests;

/** CreateNoteRequest: { body } */
class CreateNoteRequest extends ClientScopedRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('body'))) {
            $this->merge(['body' => trim($this->input('body'))]);
        }
    }

    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'body' => ['required', 'string', 'max:5000'],
        ]);
    }

    public function messages(): array
    {
        return ['body.required' => 'Note is empty'];
    }
}
