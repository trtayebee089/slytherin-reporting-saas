<?php

namespace App\Http\Requests;

use App\Enums\Marketplace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** CreateClientRequest: { name, marketplaces, timezone, sellerIds? } */
class CreateClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_array($ids = $this->input('sellerIds'))) {
            $this->merge(['sellerIds' => SellerIds::normalize($ids)]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'marketplaces' => ['required', 'array', 'min:1', 'max:4'],
            'marketplaces.*' => ['required', 'distinct', Rule::in(Marketplace::codes())],
            'timezone' => ['required', 'string', 'timezone:all'],
            // Seller IDs only for marketplaces the client sells in
            'sellerIds' => ['sometimes', 'array:'.implode(',', (array) $this->input('marketplaces'))],
            'sellerIds.*' => SellerIds::RULE,
        ];
    }

    public function messages(): array
    {
        return SellerIds::MESSAGES;
    }
}
