<?php

namespace App\Http\Requests;

use App\Enums\Marketplace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** AlertRule body of PUT /alerts/rules/:id (lastTriggeredAt is ignored: the server owns it) */
class AlertRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:120'],
            'metric' => ['required', Rule::in(['tacos', 'acos', 'sales_change', 'days_of_cover', 'buy_box_pct', 'rating', 'spend_no_sales'])],
            'condition' => ['required', Rule::in(['above', 'below', 'drops_by', 'rises_by'])],
            'threshold' => ['required', 'numeric', 'between:-1000000000,1000000000'],
            'marketplace' => ['required', Rule::in(Marketplace::filterValues())],
            'channel' => ['required', Rule::in(['slack', 'clickup', 'email'])],
            'severity' => ['required', Rule::in(['critical', 'high', 'medium', 'low'])],
            'enabled' => ['required', 'boolean'],
        ];
    }
}
