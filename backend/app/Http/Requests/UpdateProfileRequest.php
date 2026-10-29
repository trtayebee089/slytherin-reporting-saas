<?php

namespace App\Http\Requests;

use App\Enums\Marketplace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** UpdateProfileRequest. Email is read-only and ignored if sent. */
class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:1', 'max:120'],
            'timezone' => ['sometimes', 'string', 'timezone:all'],
            'avatarUrl' => ['sometimes', 'nullable', 'string', 'max:500', 'url:https,http'],
            'defaultMarketplace' => ['sometimes', Rule::in(Marketplace::filterValues())],
        ];
    }
}
