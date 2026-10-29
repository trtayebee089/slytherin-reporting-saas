<?php

namespace App\Http\Requests;

use App\Models\Client;
use App\Support\Tenancy\ClientAccess;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Any request that carries ?client=<slug>. Validation guarantees the parameter is present;
 * client() resolves it and throws 403 when the user may not access that client.
 */
class ClientScopedRequest extends FormRequest
{
    private ?Client $resolvedClient = null;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'client' => ['required', 'string', 'max:40'],
        ];
    }

    /** Query-string parameters are validated even on POST/PUT/PATCH bodies. */
    public function validationData(): array
    {
        return array_merge($this->query(), $this->json()->all() ?: $this->request->all());
    }

    public function client(): Client
    {
        return $this->resolvedClient ??= app(ClientAccess::class)->resolve($this->user(), (string) $this->query('client'));
    }

    public function marketplaceCodesOfClient(): array
    {
        return $this->client()->marketplaceCodes();
    }
}
