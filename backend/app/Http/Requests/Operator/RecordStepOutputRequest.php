<?php

namespace App\Http\Requests\Operator;

use App\Models\BatchStep;
use App\Models\TemplateStepOutput;
use App\Services\WorkOrder\StepDefinitions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Operator records the value of a typed step output. The rule set follows the
 * output's value type (number, boolean, date, select, picture, text), as the
 * order was released with it: the frozen step definition, not the live template
 * row, which may have been edited since. Route
 * middleware gates the operator area; the controller checks the step belongs to
 * the selected line, the output belongs to the step and the step is running.
 */
class RecordStepOutputRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // A step that is not running refuses any value (see the controller), so
        // its value is not validated: the operator gets the lock message, not a
        // field error about a value that could never be saved.
        $batchStep = $this->route('batchStep');
        if ($batchStep instanceof BatchStep && $batchStep->recordsLocked()) {
            return [];
        }

        /** @var TemplateStepOutput $output */
        $output = $this->route('output');
        // An output that is not on the step is refused by the controller; the
        // live row only keeps the rule set well-formed until then.
        $definition = ($batchStep instanceof BatchStep
            ? StepDefinitions::findOnStep($batchStep, StepDefinitions::OUTPUTS, $output->id)
            : null) ?? $output->toStepDefinition();

        return [
            'value' => match ($definition['value_type']) {
                TemplateStepOutput::TYPE_PICTURE => ['required', 'image', 'max:10240'],
                TemplateStepOutput::TYPE_NUMBER => ['required', 'numeric'],
                // Required: without it a missing value would silently record `false`
                // and satisfy the required-output gate. The UI posts '1'/'0'.
                TemplateStepOutput::TYPE_BOOLEAN => ['required', 'boolean'],
                TemplateStepOutput::TYPE_DATE => ['required', 'date'],
                TemplateStepOutput::TYPE_SELECT => ['required', Rule::in($definition['options'] ?? [])],
                default => ['required', 'string', 'max:5000'],
            },
        ];
    }
}
