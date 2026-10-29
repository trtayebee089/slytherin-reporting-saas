<?php

namespace App\Http\Requests;

class InventoryRequest extends ReportRequest
{
    protected function extraRules(): array
    {
        return [
            'status' => ['nullable', 'string', 'max:100', 'regex:/^(all|((healthy|low|critical|overstock|out_of_stock)(,(healthy|low|critical|overstock|out_of_stock))*))$/'],
        ];
    }
}
