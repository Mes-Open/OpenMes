<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Concerns\StaysOnList;
use App\Http\Controllers\Controller;
use App\Models\ProcessSegment;
use App\Models\WorkstationType;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ProcessSegmentController extends Controller
{
    use StaysOnList;

    /**
     * Display a listing of process segments.
     */
    private function workforce(): \App\Extension\Contracts\WorkforceProvider
    {
        return app(\App\Extension\Contracts\WorkforceProvider::class);
    }

    public function index(Request $request)
    {
        $workstationTypeNames = WorkstationType::pluck('name', 'id');

        return Inertia::render('admin/process-segments/Index', [
            'workstationTypeNames' => $workstationTypeNames,
            'formOptions' => Inertia::optional(fn () => $this->formOptions()),
        ]);
    }

    /**
     * Display a single process segment with cross-reference.
     */
    public function show(ProcessSegment $processSegment)
    {
        $processSegment->load(['workstationType', 'createdBy']);

        $usingSteps = $processSegment->templateSteps()
            ->with(['processTemplate.productType', 'workstation'])
            ->orderBy('step_number')
            ->get();

        // required_skill_ids is a JSON column core owns; the names behind those
        // ids come from the module that ships skills, so they are asked for
        // rather than queried. Without it the section simply lists nothing.
        $skillNames = $this->workforce()->skillNames($processSegment->required_skill_ids ?? []);

        return Inertia::render('admin/process-segments/Show', [
            'segment' => [
                ...$this->formRecord($processSegment),
                'workstation_type_name' => $processSegment->workstationType?->name,
                'created_at' => $processSegment->created_at?->toIso8601String(),
                'updated_at' => $processSegment->updated_at?->toIso8601String(),
                'created_by_name' => $processSegment->createdBy?->name,
            ],
            'usingSteps' => $usingSteps->map(fn ($step) => [
                'id' => $step->id,
                'step_number' => $step->step_number,
                'name' => $step->name,
                'workstation_name' => $step->workstation?->name,
                'template_name' => $step->processTemplate?->name,
                'product_type_name' => $step->processTemplate?->productType?->name,
                'template_url' => ($step->processTemplate && $step->processTemplate->productType)
                    ? "/admin/product-types/{$step->processTemplate->productType->id}/process-templates/{$step->processTemplate->id}"
                    : null,
            ]),
            'requiredSkills' => collect($skillNames)->map(fn ($name, $id) => [
                'id' => $id,
                'name' => $name,
            ])->values(),
            'formOptions' => Inertia::optional(fn () => $this->formOptions()),
        ]);
    }

    /**
     * Show the form for creating a new process segment.
     */
    public function create()
    {
        return Inertia::render('admin/process-segments/Create', [
            'formOptions' => $this->formOptions(),
        ]);
    }

    /**
     * Store a newly created process segment.
     */
    public function store(Request $request)
    {
        $validated = $this->validatePayload($request);
        $validated['created_by_id'] = $request->user()?->id;
        $validated['is_active'] = $request->boolean('is_active', true);

        ProcessSegment::create($validated);

        return $this->saved($request, redirect()->route('admin.process-segments.index'),
            __('Process segment created successfully.'));
    }

    /**
     * Show the form for editing the specified process segment.
     */
    public function edit(ProcessSegment $processSegment)
    {
        return Inertia::render('admin/process-segments/Edit', [
            'segment' => $this->formRecord($processSegment),
            'formOptions' => $this->formOptions(),
        ]);
    }

    /**
     * Update the specified process segment.
     */
    public function update(Request $request, ProcessSegment $processSegment)
    {
        $validated = $this->validatePayload($request, $processSegment);
        // A save that doesn't mention the flag leaves it alone.
        $validated['is_active'] = $request->boolean('is_active', $processSegment->is_active);

        $processSegment->update($validated);

        return $this->saved($request, redirect()->route('admin.process-segments.show', $processSegment),
            __('Process segment updated successfully.'));
    }

    /**
     * Remove the specified process segment.
     *
     * Guards against deletion when any TemplateStep still references it — a
     * silent FK nullOnDelete would erase the link from work-order recipes.
     */
    public function destroy(ProcessSegment $processSegment)
    {
        $usage = $processSegment->templateSteps()->count();

        if ($usage > 0) {
            return redirect()->route('admin.process-segments.index')
                ->with('error', __('Cannot delete — used by :n template step(s).', ['n' => $usage]));
        }

        $processSegment->delete();

        return redirect()->route('admin.process-segments.index')
            ->with('success', __('Process segment deleted successfully.'));
    }

    // ── Shared validation + form data ─────────────────────────────────────

    /** Everything the form binds, so an edit never saves back a field it wasn't given. */
    private function formRecord(ProcessSegment $segment): array
    {
        return $segment->only(
            'id', 'code', 'name', 'description', 'segment_type', 'workstation_type_id',
            'estimated_duration_minutes', 'required_operators', 'standard_instruction',
            'required_skill_ids', 'parameters', 'is_active'
        );
    }

    private function formOptions(): array
    {
        return [
            'workstationTypes' => WorkstationType::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'skills' => $this->workforce()->skillOptions(),
            'segmentTypes' => ProcessSegment::TYPES,
        ];
    }

    private function validatePayload(Request $request, ?ProcessSegment $segment = null): array
    {
        $tenantId = $request->user()?->tenant_id;
        $segmentId = $segment?->id;

        $rules = [
            'code' => [
                'required',
                'string',
                'max:50',
                Rule::unique('process_segments', 'code')
                    ->where(fn ($q) => $q->where('tenant_id', $tenantId))
                    ->ignore($segmentId),
            ],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:4000'],
            'segment_type' => ['required', Rule::in(ProcessSegment::TYPES)],
            'workstation_type_id' => ['nullable', 'integer', 'exists:workstation_types,id'],
            'estimated_duration_minutes' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:100000'],
            'required_operators' => ['required', 'integer', 'min:1', 'max:50'],
            'standard_instruction' => ['nullable', 'string', 'max:8000'],
            'required_skill_ids' => ['nullable', 'array'],
            'required_skill_ids.*' => ['integer', \Illuminate\Validation\Rule::in(array_column($this->workforce()->skillOptions(), 'id'))],
            'parameters_raw' => ['nullable', 'string', 'max:8000'],
        ];

        $validated = $request->validate($rules);

        // Parse JSON parameters from the textarea.
        $raw = trim((string) ($validated['parameters_raw'] ?? ''));
        unset($validated['parameters_raw']);
        if ($raw === '') {
            $validated['parameters'] = null;
        } else {
            $decoded = json_decode($raw, true);
            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
                abort(redirect()->back()->withInput()->withErrors([
                    'parameters_raw' => __('Parameters must be a valid JSON object.'),
                ]));
            }
            $validated['parameters'] = $decoded;
        }

        // Normalise empty skill list to null for storage.
        if (empty($validated['required_skill_ids'])) {
            $validated['required_skill_ids'] = null;
        }

        return $validated;
    }
}
