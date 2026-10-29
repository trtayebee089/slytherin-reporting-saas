<?php

namespace App\Http\Requests;

/** AskRequest: filters (query string, repeated in the body by the UI) + { question } */
class AskRequest extends ReportRequest
{
    public function validationData(): array
    {
        return array_merge($this->query(), ['question' => $this->json('question')]);
    }

    protected function extraRules(): array
    {
        return [
            'question' => ['required', 'string', 'min:2', 'max:500'],
        ];
    }
}
