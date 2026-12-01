<?php

namespace App\Http\Requests\Api\V1;

use App\Models\EmployeeActivity;
use App\Models\Worker;
use App\Models\WorkOrder;
use App\Rules\VisibleToCaller;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create (POST) and update (PATCH) of an employee time record. On update every
 * field is optional; the ids must point at rows the caller's tenant can see.
 */
class EmployeeActivityRequest extends FormRequest
{
    public function authorize(): bool
    {
        $activity = $this->route('employeeActivity');

        return $activity instanceof EmployeeActivity
            ? $this->user()?->can('update', $activity) ?? false
            : $this->user()?->can('create', EmployeeActivity::class) ?? false;
    }

    public function rules(): array
    {
        $presence = $this->route('employeeActivity') ? 'sometimes' : 'required';

        return [
            'worker_id' => [$presence, 'bail', 'integer', new VisibleToCaller(fn () => Worker::query())],
            'type' => [$presence, Rule::in(EmployeeActivity::TYPES)],
            'custom_code' => ['nullable', 'string', 'max:64'],
            'label' => ['nullable', 'string', 'max:255'],
            'starts_at' => [$presence, 'date'],
            'ends_at' => [$presence, 'date'],
            'work_order_id' => ['nullable', 'bail', 'integer', new VisibleToCaller(fn () => WorkOrder::query())],
            'line_id' => ['nullable', 'bail', 'integer', VisibleToCaller::line()],
            'step_name' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * The end must follow the start of the record as it will be saved: on a
     * PATCH that changes only one side, the other comes from the stored row.
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->hasAny(['starts_at', 'ends_at'])) {
                    return;
                }

                $existing = $this->route('employeeActivity');
                $start = $this->input('starts_at', $existing?->starts_at);
                $end = $this->input('ends_at', $existing?->ends_at);

                if ($start !== null && $end !== null && Carbon::parse($end)->lte(Carbon::parse($start))) {
                    $validator->errors()->add('ends_at', __('validation.after', ['attribute' => 'ends at', 'date' => 'starts at']));
                }
            },
        ];
    }
}
