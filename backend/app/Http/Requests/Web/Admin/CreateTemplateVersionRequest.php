<?php

namespace App\Http\Requests\Web\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * "New version" of a process template (a full copy). Nothing to fill in: the
 * route sits behind the admin production tab, like editing the template.
 */
class CreateTemplateVersionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [];
    }
}
