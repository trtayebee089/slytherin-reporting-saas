<?php

namespace App\Http\Requests;

use App\Enums\Marketplace;
use Illuminate\Foundation\Http\FormRequest;

/** UpdateClientRequest: { name?, timezone?, sellerIds?: { US: "A1B2…" | null, … } } */
class UpdateClientRequest extends FormRequest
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
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'timezone' => ['sometimes', 'string', 'timezone:all'],
            'sellerIds' => ['sometimes', 'array:'.implode(',', Marketplace::codes())],
            'sellerIds.*' => SellerIds::RULE,
        ];
    }

    public function messages(): array
    {
        return SellerIds::MESSAGES;
    }
}
