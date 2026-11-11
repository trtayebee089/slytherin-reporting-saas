<?php

namespace App\Http\Requests;

use App\Enums\Marketplace;
use Illuminate\Foundation\Http\FormRequest;

/**
 * UpdateClientRequest: { name?, timezone?, addMarketplaces?: ["CA", …], sellerIds?: { US: "A1B2…" | null, … } }
 * Marketplaces can be added, never removed (their imported data would be orphaned).
 */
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
            'addMarketplaces' => ['sometimes', 'array', 'max:'.count(Marketplace::codes())],
            'addMarketplaces.*' => ['string', 'distinct', 'in:'.implode(',', Marketplace::codes())],
            'sellerIds' => ['sometimes', 'array:'.implode(',', Marketplace::codes())],
            'sellerIds.*' => SellerIds::RULE,
        ];
    }

    public function messages(): array
    {
        return SellerIds::MESSAGES;
    }
}
