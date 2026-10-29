<?php

namespace App\Http\Requests;

use App\Enums\Marketplace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** CreateClientRequest: { name, marketplaces, timezone } */
class CreateClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'marketplaces' => ['required', 'array', 'min:1', 'max:4'],
            'marketplaces.*' => ['required', 'distinct', Rule::in(Marketplace::codes())],
            'timezone' => ['required', 'string', 'timezone:all'],
        ];
    }
}
