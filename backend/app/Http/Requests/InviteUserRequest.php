<?php

namespace App\Http\Requests;

use App\Enums\Role;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** InviteUserRequest: { email, role, clients } */
class InviteUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => strtolower(trim($this->input('email')))]);
        }
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', Rule::enum(Role::class)],
            // Admins see every client, so they may be invited without a client list
            'clients' => [Rule::requiredIf(fn () => $this->input('role') !== Role::Admin->value), 'array', 'max:200'],
            'clients.*' => ['string', 'distinct', Rule::exists('clients', 'slug')],
        ];
    }

    public function messages(): array
    {
        return ['email.unique' => 'A user with this email already exists.'];
    }
}
