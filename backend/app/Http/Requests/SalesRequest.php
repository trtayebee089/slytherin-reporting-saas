<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class SalesRequest extends ReportRequest
{
    protected function extraRules(): array
    {
        return [
            'granularity' => ['nullable', Rule::in(['day', 'week', 'month'])],
        ];
    }
}
