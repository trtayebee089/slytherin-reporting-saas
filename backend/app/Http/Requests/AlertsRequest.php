<?php

namespace App\Http\Requests;

class AlertsRequest extends ReportRequest
{
    protected function extraRules(): array
    {
        return [
            'severity' => ['nullable', 'string', 'max:60', 'regex:/^((critical|high|medium|low)(,(critical|high|medium|low))*)$/'],
            'source' => ['nullable', 'string', 'max:100', 'regex:/^((Inventory|Ads|Sales|Compliance|Reviews|ClickUp)(,(Inventory|Ads|Sales|Compliance|Reviews|ClickUp))*)$/'],
            'status' => ['nullable', 'string', 'max:40', 'regex:/^((open|snoozed|resolved)(,(open|snoozed|resolved))*)$/'],
            'owner' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
