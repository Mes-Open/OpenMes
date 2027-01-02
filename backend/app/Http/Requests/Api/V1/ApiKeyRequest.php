<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\AllowsModuleFields;
use App\Support\ApiScopeRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates create/update of an API key with granted scopes. The secret itself is
 * generated server-side and never accepted from the client, so only metadata
 * (name, scopes, IP allowlist, expiry, active state, linked integration) is
 * validated here. Authorization is the route's role:Admin middleware.
 */
class ApiKeyRequest extends FormRequest
{
    use AllowsModuleFields;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->withModuleFields([
            'name' => ['required', 'string', 'max:120'],
            'integration_config_id' => [
                'nullable',
                Rule::exists('integration_configs', 'id')->whereNull('deleted_at')
                    ->where(fn ($q) => $q->when($this->user()?->tenant_id, fn ($q, $tenant) => $q->where('tenant_id', $tenant))),
            ],
            'scopes' => ['required', 'array', 'list', 'min:1'],
            // What the key already holds may stay: a scope of a disabled module
            // must not block an unrelated edit (#345).
            'scopes.*' => [Rule::in([...ApiScopeRegistry::values(), ...($this->route('apiKey')?->scopes ?? [])])],
            'ip_allowlist' => ['nullable', 'array', 'list'],
            'ip_allowlist.*' => ['ip'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'is_active' => ['nullable', 'boolean'],
        ]);
    }

    public function attributes(): array
    {
        return ['scopes.*' => __('permission')];
    }

    /** Fields an installed module adds to the key form (e.g. its plant). */
    protected function moduleFieldFilter(): string
    {
        return 'validation.api_keys';
    }

    protected function moduleFieldContext(): array
    {
        return ['action' => $this->moduleFieldAction(), 'apiKey' => $this->route('apiKey')];
    }
}
