<?php

namespace App\Http\Requests;

use App\Enums\Role;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /settings/users/:id. The contract sends { role }; `status` (active | disabled) is a
 * backwards-compatible extension for account activation and deactivation.
 */
class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'role' => ['required_without:status', Rule::enum(Role::class)],
            'status' => ['required_without:role', Rule::in(['active', 'disabled'])],
        ];
    }
}
