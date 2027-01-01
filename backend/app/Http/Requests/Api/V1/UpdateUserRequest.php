<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // policy enforced in controller
    }

    public function rules(): array
    {
        $userId = $this->route('user')?->id;

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255', 'regex:/^[\p{L}\p{N}\s\.\-\']+$/u'],
            'username' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('users', 'username')->ignore($userId)],
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($userId)],
            'account_type' => ['sometimes', 'required', 'in:user,workstation'],
            // A person's account always holds a role, as it does when created:
            // left out, the roles it has stay; sent empty, it is refused rather
            // than stripping every role. A workstation account is always an
            // Operator, whatever is sent.
            'role' => ['sometimes', Rule::requiredIf(fn () => $this->targetAccountType() === 'user'), 'nullable', 'string', 'exists:roles,name'],
            'workstation_id' => ['sometimes', 'nullable', 'integer', 'exists:workstations,id'],
            'worker_id' => ['sometimes', 'nullable', 'integer', 'exists:workers,id', Rule::unique('users', 'worker_id')->whereNull('deleted_at')->ignore($userId)],
            'force_password_change' => ['sometimes', 'boolean'],
            'line_ids' => ['sometimes', 'nullable', 'array'],
            'line_ids.*' => ['integer', 'exists:lines,id'],
        ];
    }

    /** The account type after this update: the one sent, else the one it has. */
    private function targetAccountType(): ?string
    {
        return $this->input('account_type') ?? $this->route('user')?->account_type;
    }

    public function messages(): array
    {
        return [
            'name.regex' => 'Name may only contain letters, numbers, spaces, dots, hyphens, and apostrophes.',
            'worker_id.unique' => 'This worker already has a user account.',
        ];
    }
}
