<?php

namespace App\Http\Requests;

class ProductsRequest extends ReportRequest
{
    protected function extraRules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:200'],
        ];
    }
}
