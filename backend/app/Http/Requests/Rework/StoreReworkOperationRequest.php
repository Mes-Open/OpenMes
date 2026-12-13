<?php

namespace App\Http\Requests\Rework;

use App\Models\Issue;
use App\Rules\WholePieces;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Send pieces of a non-conformance back to an earlier operation (#400).
 * Route-gated to Supervisor|Admin; here the issue's work order must also be
 * one the caller may change.
 */
class StoreReworkOperationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $issue = $this->route('issue');
        if (! $issue instanceof Issue || ! $this->user()) {
            return false;
        }

        // An order that is there but not found is one this person may not see.
        return $issue->work_order_id === null
            || ($issue->workOrder !== null && $this->user()->can('update', $issue->workOrder));
    }

    public function rules(): array
    {
        $step = fn () => Rule::exists('batch_steps', 'id')->whereNull('deleted_at');
        $issue = $this->route('issue');
        $issue = $issue instanceof Issue ? $issue : null;

        return [
            'quantity' => ['required', 'numeric', 'gt:0', 'max:9999999', new WholePieces($issue?->workOrder?->productType)],
            'reason' => ['required', 'string', 'max:2000'],
            'target_batch_step_id' => ['required', 'bail', 'integer', $step()],
            // Defaults to the issue's step.
            'source_batch_step_id' => ['nullable', 'bail', 'integer', $step()],
        ];
    }
}
