<?php

namespace App\Http\Requests\Api\V1;

use App\Models\EmployeeActivityCustomType;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** Create (POST) and update (PATCH) of a tenant's custom activity type. */
class EmployeeActivityCustomTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $type = $this->route('employeeActivityCustomType');

        return $type instanceof EmployeeActivityCustomType
            ? $this->user()?->can('update', $type) ?? false
            : $this->user()?->can('create', EmployeeActivityCustomType::class) ?? false;
    }

    public function rules(): array
    {
        $existing = $this->route('employeeActivityCustomType');
        $presence = $existing ? 'sometimes' : 'required';

        return [
            'code' => [$presence, 'string', 'max:64', $this->uniqueInTenant($existing)],
            'label' => [$presence, 'string', 'max:255'],
            'color' => ['sometimes', 'nullable', 'string', 'max:16'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:32'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The database key is (code, tenant_id). Asking through the model applies
     * the tenant scope, so a code another tenant uses neither blocks this one
     * nor reveals that it exists.
     */
    private function uniqueInTenant(?EmployeeActivityCustomType $existing): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($existing) {
            $taken = EmployeeActivityCustomType::query()
                ->where('code', $value)
                ->when($existing, fn ($q) => $q->whereKeyNot($existing->getKey()))
                ->exists();

            if ($taken) {
                $fail('validation.unique')->translate();
            }
        };
    }
}
