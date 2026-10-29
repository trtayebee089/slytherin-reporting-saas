<?php

namespace App\Http\Requests;

class AdTableRequest extends ReportRequest
{
    protected function extraRules(): array
    {
        return [
            'status' => ['nullable', 'string', 'max:60', 'regex:/^(all|((enabled|paused|archived)(,(enabled|paused|archived))*))$/'],
            'type' => ['nullable', 'string', 'max:20', 'regex:/^(all|((SP|SB|SD)(,(SP|SB|SD))*))$/'],
            'minSpend' => ['nullable', 'numeric', 'min:0'],
            'campaignId' => ['nullable', 'string', 'max:64'],
            'search' => ['nullable', 'string', 'max:200'],
        ];
    }
}
