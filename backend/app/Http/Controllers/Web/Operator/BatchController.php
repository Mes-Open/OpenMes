<?php

namespace App\Http\Controllers\Web\Operator;

use App\Exceptions\InsufficientStockException;
use App\Exceptions\StepRegeneratedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Operator\CompleteBatchStepRequest;
use App\Http\Requests\Operator\RecordStepOutputRequest;
use App\Http\Requests\Operator\RecordStepQuantityRequest;
use App\Http\Requests\Operator\RecordStepTimeRequest;
use App\Http\Requests\Operator\SkipStepRequest;
use App\Http\Requests\Operator\StartStepRequest;
use App\Http\Requests\Operator\StoreBatchRequest;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\BatchStepChecklistCompletion;
use App\Models\BatchStepDocument;
use App\Models\BatchStepOutputValue;
use App\Models\TemplateStepChecklistItem;
use App\Models\TemplateStepOutput;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Lot\BatchReleaseService;
use App\Services\Lot\LotService;
use App\Services\Material\MaterialAllocationService;
use App\Services\Media\ImageSanitizer;
use App\Services\Production\OperatorWorkstationSelection;
use App\Services\Production\PackagingChecklistService;
use App\Services\Production\ProcessConfirmationService;
use App\Services\Production\QualityCheckService;
use App\Services\Production\StepTimeService;
use App\Services\WorkOrder\BatchService;
use App\Services\WorkOrder\StepDefinitions;
use App\Services\WorkOrder\WorkOrderService;
use Illuminate\Http\Request;

class BatchController extends Controller
{
    public function __construct(
        protected WorkOrderService $workOrderService,
        protected LotService $lotService,
        protected BatchReleaseService $releaseService,
        protected ProcessConfirmationService $confirmationService,
        protected QualityCheckService $qcService,
        protected PackagingChecklistService $checklistService,
        protected BatchService $batchService,
        protected MaterialAllocationService $allocationService,
    ) {}

    /**
     * Read-only proposal for the WO-time lot-picking modal shown before a step
     * starts. Returns the materials this step start would lot-pick, each with the
     * proposed split + candidate lots. Empty list → the UI skips the modal.
     */
    public function pickPreview(Request $request, BatchStep $batchStep)
    {
        if (! $this->servesStep($request, $batchStep)) {
            return response()->json(['message' => __('This step does not belong to the selected line.')], 403);
        }

        return response()->json([
            'materials' => \App\Support\RecipeVisibility::pickPreview($this->allocationService->pickPreviewForStep($batchStep)),
        ]);
    }

    /**
     * Start a batch step (React replacement for the old Livewire BatchStepList).
     * Delegates to BatchService::startStep, which also allocates BOM materials.
     * Optionally accepts operator-chosen lot picks (WO-time "suggest + override").
     */
    public function startStep(StartStepRequest $request, BatchStep $batchStep)
    {
        \Log::debug('startStep called', [
            'step_id' => $batchStep->id,
            'user_id' => $request->user()->id,
            'selected_line_id' => $request->session()->get('selected_line_id'),
        ]);

        if (! $this->servesStep($request, $batchStep)) {
            \Log::warning('servesStep failed', [
                'step_id' => $batchStep->id,
                'user_id' => $request->user()->id,
            ]);

            return back()->with('error', __('This step does not belong to the selected line.'));
        }

        try {
            $picksByMaterial = $this->reshapePicks($request->validated()['picks'] ?? []);
            $this->batchService->startStep($batchStep, $request->user(), $picksByMaterial);
            \Log::debug('startStep succeeded', ['step_id' => $batchStep->id]);

            return back()->with('success', __('Step started. Materials have been allocated.'));
        } catch (InsufficientStockException|\DomainException $e) {
            \Log::warning('startStep domain error', ['step_id' => $batchStep->id, 'message' => $e->getMessage()]);

            return back()->withErrors(['picks' => $e->getMessage()])->with('error', $e->getMessage());
        } catch (\Exception $e) {
            \Log::error('startStep exception', ['step_id' => $batchStep->id, 'message' => $e->getMessage(), 'exception' => $e]);

            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Reshape the validated picks payload into a material-keyed map for the
     * allocation service: [material_id => [['material_lot_id'=>, 'picked_qty'=>], ...]].
     *
     * @param  array<int, array{material_id: int, lots: array<int, array{material_lot_id: int, picked_qty: float}>}>  $picks
     * @return array<int, array<int, array{material_lot_id: int, picked_qty: float|null}>>
     */
    private function reshapePicks(array $picks): array
    {
        $out = [];
        foreach ($picks as $row) {
            $materialId = (int) ($row['material_id'] ?? 0);
            if ($materialId <= 0) {
                continue;
            }
            foreach ($row['lots'] ?? [] as $lot) {
                $out[$materialId][] = [
                    'material_lot_id' => (int) $lot['material_lot_id'],
                    // Null when the lot was chosen without a quantity (#344): filled server-side.
                    'picked_qty' => isset($lot['picked_qty']) && $lot['picked_qty'] !== '' ? (float) $lot['picked_qty'] : null,
                ];
            }
        }

        return $out;
    }

    /**
     * Complete a batch step.
     */
    public function completeStep(CompleteBatchStepRequest $request, BatchStep $batchStep)
    {
        if (! $this->servesStep($request, $batchStep)) {
            return back()->with('error', __('This step does not belong to the selected line.'));
        }

        // Operator-confirmed actual times (ISA-95 L3, #52) — from the completion
        // modal shown only for steps with standard times configured.
        try {
            $this->batchService->completeStep($batchStep, $request->user(), $request->validated());

            return back()->with('success', __('Step completed.'));
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /** Save an auditable correction to a running manual step. */
    public function correctQuantity(\App\Http\Requests\Operator\CorrectStepQuantityRequest $request, BatchStep $batchStep)
    {
        if (! $this->servesStep($request, $batchStep)) {
            return back()->withErrors(['good_qty' => __('This step does not belong to the selected line.')]);
        }
        try {
            $data = $request->validated();
            $this->batchService->correctGoodQuantity($batchStep, $request->user(), (float) $data['good_qty'], (float) $data['expected_good_qty'], $data['reason']);

            return back()->with('success', __('Quantity correction saved.'));
        } catch (\Exception $e) {
            return back()->withErrors(['good_qty' => $e->getMessage()]);
        }
    }

    /**
     * Log pieces leaving a running step (good → next station, scrap → lost).
     * Rule violations (nothing logged, more than is waiting, step not running)
     * come back as a field error so the quick-log form shows them in place.
     */
    public function recordQuantity(RecordStepQuantityRequest $request, BatchStep $batchStep)
    {
        // Every refusal comes back as the `good_qty` field error, which the
        // quick-log form shows in place (and keeps what was typed). A flash as
        // well would show the same message twice; a flash alone would read as
        // success to the page and clear the form.
        if (! $this->servesStep($request, $batchStep)) {
            return back()->withErrors(['good_qty' => __('This step does not belong to the selected line.')]);
        }

        try {
            $args = [$batchStep, $request->user(), $request->goodQty(), $request->scrapQty(), $request->validated()['notes'] ?? null];
            $request->throughStation()
                ? $this->batchService->recordQuantityThroughStation(...$args)
                : $this->batchService->recordQuantity(...$args);

            return back()->with('success', __('Quantities logged.'));
        } catch (\Exception $e) {
            return back()->withErrors(['good_qty' => $e->getMessage()]);
        }
    }

    /**
     * Validate a mandatory document attached to a step (shop-floor document
     * control). Records who validated it and when; once validated, the step's
     * completion gate clears. Idempotent.
     */
    public function validateDocument(Request $request, BatchStepDocument $batchStepDocument)
    {
        $batchStepDocument->loadMissing('batchStep');
        $step = $batchStepDocument->batchStep;

        if (! $step || ! $this->servesStep($request, $step)) {
            return back()->with('error', __('This document does not belong to the selected line.'));
        }

        $batchStepDocument->markValidated($request->user());

        return back()->with('success', __('Document validated.'));
    }

    /**
     * Record the operator's acknowledgement that they have read this step's
     * critical instructions. Only steps flagged `requires_confirmation` need it;
     * once acknowledged (who/when recorded) the step's completion gate clears.
     * Idempotent.
     */
    public function confirmInstructions(Request $request, BatchStep $batchStep)
    {
        if (! $this->servesStep($request, $batchStep)) {
            return back()->with('error', __('This step does not belong to the selected line.'));
        }

        if (! $batchStep->requires_confirmation) {
            return back()->with('error', __('This step does not require read-confirmation.'));
        }

        try {
            $batchStep->markReadConfirmed($request->user());
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Instructions acknowledged.'));
    }

    /**
     * Operator and machine time on a running step (#400): the operator clocks
     * themselves on / off, or starts / stops the machine. Machine time runs on
     * the step's workstation, else on the terminal's selected one.
     */
    public function recordTime(RecordStepTimeRequest $request, BatchStep $batchStep, string $kind, string $action, StepTimeService $time)
    {
        if (! $this->servesStep($request, $batchStep)) {
            return back()->with('error', __('This step does not belong to the selected line.'));
        }

        $user = $request->user();

        try {
            if ($kind === 'labor') {
                $action === 'start' ? $time->startLabor($batchStep, $user) : $time->stopLabor($batchStep, $user);

                return back()->with('success', $action === 'start' ? __('Clocked on.') : __('Clocked off.'));
            }

            $workstation = $batchStep->workstation
                ?? Workstation::find($request->session()->get('selected_workstation_id'));
            $action === 'start'
                ? $time->startMachine($batchStep, $workstation, $user)
                : $time->stopMachine($batchStep, null, $user);

            return back()->with('success', $action === 'start' ? __('Machine time started.') : __('Machine time stopped.'));
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Stream a step document's uploaded file to the operator so they can read it
     * before validating (line-scoped). Range-enabled via response()->file().
     */
    public function showDocumentFile(Request $request, BatchStepDocument $batchStepDocument)
    {
        $batchStepDocument->loadMissing('batchStep');
        $step = $batchStepDocument->batchStep;

        if (! $step || ! $this->servesStep($request, $step)) {
            abort(403);
        }
        abort_unless($batchStepDocument->file_path && \Illuminate\Support\Facades\Storage::exists($batchStepDocument->file_path), 404);

        // Only render a narrow safelist inline; anything else (HTML, SVG, ...) is
        // forced to download, so an uploaded document can't run script in the
        // operator's session. nosniff stops the browser second-guessing the type.
        $inlineSafe = ['application/pdf', 'image/png', 'image/jpeg', 'image/webp', 'image/gif', 'video/mp4', 'video/webm'];
        $mime = $batchStepDocument->mime_type ?? 'application/octet-stream';
        $disposition = in_array($mime, $inlineSafe, true) ? 'inline' : 'attachment';

        return response()->file(\Illuminate\Support\Facades\Storage::path($batchStepDocument->file_path), [
            'Content-Type' => $mime,
            'Content-Disposition' => $disposition.'; filename="'.addslashes($batchStepDocument->original_name ?? 'document').'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * Toggle a work-instruction checklist item on a step: tick it (recording who
     * and when) or un-tick it. The item is defined on the step's template; we
     * verify it belongs to this step's template and step number before recording.
     */
    public function toggleChecklistItem(Request $request, BatchStep $batchStep, TemplateStepChecklistItem $checklistItem)
    {
        // The route binds trashed rows (for the template row); a deleted batch step is
        // still gone — regenerated after a template edit, so the screen is stale.
        throw_if($batchStep->trashed(), StepRegeneratedException::class);

        if (! $this->servesStep($request, $batchStep)) {
            return back()->with('error', __('This step does not belong to the selected line.'));
        }

        // Anti-IDOR: the item must be one the order was released with on this step
        // (process snapshot). Bound with trashed rows, so an item deleted from the
        // template later can still be ticked on an order that was released with it.
        if (! StepDefinitions::stepHas($batchStep, StepDefinitions::CHECKLIST, $checklistItem->id)) {
            return back()->with('error', __('This checklist item does not belong to this step.'));
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $batchStep, $checklistItem) {
            if ($this->stepRecordsLockedForUpdate($batchStep)) {
                return $this->stepRecordsLockedResponse($request);
            }

            $existing = BatchStepChecklistCompletion::where('batch_step_id', $batchStep->id)
                ->where('checklist_item_id', $checklistItem->id)
                ->first();

            if ($existing) {
                $existing->delete();

                return back()->with('success', __('Checklist item unchecked.'));
            }

            BatchStepChecklistCompletion::create([
                'batch_step_id' => $batchStep->id,
                'checklist_item_id' => $checklistItem->id,
                'checked_by_id' => $request->user()->id,
                'checked_at' => now(),
            ]);

            return back()->with('success', __('Checklist item checked.'));
        });
    }

    /**
     * Record (or overwrite) the operator's value for a typed step output (#B).
     * Scalars write the typed column; a `picture` output sanitises + stores the
     * uploaded image on the private disk. Re-recording soft-deletes the prior
     * value (audit preserved) and inserts a fresh one.
     */
    public function recordOutput(RecordStepOutputRequest $request, BatchStep $batchStep, TemplateStepOutput $output, ImageSanitizer $sanitizer)
    {
        // The route binds trashed rows (for the template row); a deleted batch step is
        // still gone — regenerated after a template edit, so the screen is stale.
        throw_if($batchStep->trashed(), StepRegeneratedException::class);

        if (! $this->servesStep($request, $batchStep)) {
            return back()->with('error', __('This step does not belong to the selected line.'));
        }

        // Anti-IDOR: the output must be one the order was released with on this
        // step (see toggleChecklistItem()).
        // Its type is the one the order was released with (see RecordStepOutputRequest).
        $definition = StepDefinitions::findOnStep($batchStep, StepDefinitions::OUTPUTS, $output->id);
        if (! $definition) {
            return back()->with('error', __('This output does not belong to this step.'));
        }

        if ($batchStep->recordsLocked()) {
            return $this->stepRecordsLockedResponse($request);
        }

        $valueType = $definition['value_type'];
        $value = $request->validated()['value'];
        $attrs = [
            'batch_step_id' => $batchStep->id,
            'output_id' => $output->id,
            'recorded_by_id' => $request->user()->id,
            'recorded_at' => now(),
        ];

        if ($valueType === TemplateStepOutput::TYPE_PICTURE) {
            try {
                $clean = $sanitizer->sanitize($value->getRealPath());
            } catch (\InvalidArgumentException $e) {
                return back()->with('error', __('The uploaded file is not a valid image.'));
            }
            $path = 'batch-step-outputs/'.\Illuminate\Support\Str::random(40).'.'.$clean['extension'];
            // Pin to the private disk explicitly: the default disk follows
            // FILESYSTEM_DISK, and a `public` default would web-expose the file.
            \Illuminate\Support\Facades\Storage::disk('local')->put($path, $clean['bytes']);
            $attrs += [
                'file_path' => $path,
                'original_name' => $value->getClientOriginalName(),
                'mime_type' => $clean['mime'],
                'file_size' => strlen($clean['bytes']),
            ];
        } else {
            $attrs += $this->scalarOutputAttrs($valueType, $value);
        }

        // Overwrite: soft-delete any live value, then insert the new one (keeps the
        // partial-unique index happy and preserves the prior value as audit). Both
        // steps run in one transaction with the live rows locked, so a failed insert
        // can't leave the output with no value and two concurrent posts can't both
        // pass the delete and then collide on the partial-unique index.
        $recorded = \Illuminate\Support\Facades\DB::transaction(function () use ($batchStep, $output, $attrs) {
            if ($this->stepRecordsLockedForUpdate($batchStep)) {
                return false;
            }
            BatchStepOutputValue::where('batch_step_id', $batchStep->id)
                ->where('output_id', $output->id)
                ->lockForUpdate()
                ->get()->each->delete();
            BatchStepOutputValue::create($attrs);

            return true;
        });

        if (! $recorded) {
            // The step was completed between the early check and the write.
            if (isset($attrs['file_path'])) {
                \Illuminate\Support\Facades\Storage::disk('local')->delete($attrs['file_path']);
            }

            return $this->stepRecordsLockedResponse($request);
        }

        return back()->with('success', __('Output recorded'));
    }

    /**
     * Map a validated scalar output value to its typed column.
     *
     * @return array<string, mixed>
     */
    private function scalarOutputAttrs(string $valueType, mixed $value): array
    {
        return match ($valueType) {
            TemplateStepOutput::TYPE_NUMBER => ['value_number' => $value],
            TemplateStepOutput::TYPE_BOOLEAN => ['value_boolean' => (bool) $value],
            TemplateStepOutput::TYPE_DATE => ['value_date' => $value],
            default => ['value_text' => $value],
        };
    }

    /**
     * BatchStep::recordsLocked() on the step re-read under a row lock, for use
     * inside the write's transaction: completeStep() locks the same row, so a
     * tick or a value can't slip in while the step is being completed.
     */
    private function stepRecordsLockedForUpdate(BatchStep $batchStep): bool
    {
        return BatchStep::whereKey($batchStep->id)->lockForUpdate()->first()?->recordsLocked() ?? true;
    }

    /**
     * Refusal for a write to a step's checklist or outputs while the step is not
     * running (see BatchStep::recordsLocked()): 422 for JSON callers, an error
     * flash on the redirect back for the operator page.
     */
    private function stepRecordsLockedResponse(Request $request)
    {
        $message = __('Checklist and outputs can only be recorded while the step is in progress.');

        return $request->expectsJson()
            ? response()->json(['message' => $message], 422)
            : back()->with('error', $message);
    }

    /**
     * Serve an operator-recorded output picture (private disk, line-scoped, safe
     * inline mime + nosniff). Mirrors showDocumentFile().
     */
    public function showOutputFile(Request $request, BatchStepOutputValue $batchStepOutputValue)
    {
        $batchStepOutputValue->loadMissing('batchStep');
        $step = $batchStepOutputValue->batchStep;

        if (! $step || ! $this->servesStep($request, $step)) {
            abort(403);
        }
        abort_unless($batchStepOutputValue->file_path && \Illuminate\Support\Facades\Storage::disk('local')->exists($batchStepOutputValue->file_path), 404);

        $inlineSafe = ['image/png', 'image/jpeg', 'image/webp'];
        $mime = $batchStepOutputValue->mime_type ?? 'application/octet-stream';
        $disposition = in_array($mime, $inlineSafe, true) ? 'inline' : 'attachment';

        return response()->file(\Illuminate\Support\Facades\Storage::disk('local')->path($batchStepOutputValue->file_path), [
            'Content-Type' => $mime,
            'Content-Disposition' => $disposition.'; filename="'.addslashes($batchStepOutputValue->original_name ?? 'output').'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * Skip an optional or variant step. Reason is optional and stored for audit.
     */
    public function skipStep(SkipStepRequest $request, BatchStep $batchStep)
    {
        if (! $this->servesStep($request, $batchStep)) {
            return back()->with('error', __('This step does not belong to the selected line.'));
        }

        try {
            $this->batchService->skipStep($batchStep, $request->user(), $request->validated('skip_reason'));

            return back()->with('success', __('Step skipped.'));
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Choose a variant within its group (activates this step, skips siblings).
     */
    public function chooseVariant(Request $request, BatchStep $batchStep)
    {
        if (! $this->servesStep($request, $batchStep)) {
            return back()->with('error', __('This step does not belong to the selected line.'));
        }

        try {
            $this->batchService->chooseVariant($batchStep, $request->user());

            return back()->with('success', __('Variant selected.'));
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Guard: the step's order runs on the operator's selected line, or - with
     * workstation routing on - the step is assigned to their workstation.
     */
    private function servesStep(Request $request, BatchStep $batchStep): bool
    {
        return app(OperatorWorkstationSelection::class)->servesStep($request, $batchStep);
    }

    public function store(StoreBatchRequest $request)
    {
        $workOrder = WorkOrder::find($request->input('work_order_id'));

        if (! app(OperatorWorkstationSelection::class)->servesWorkOrder($request, $workOrder)) {
            return back()->with('error', __('This work order does not belong to the selected line.'));
        }

        // The plan check and the new batch under one work-order lock (the one
        // createBatch() takes too): two operators batching the last pieces at
        // once must not both pass the check against the same remainder.
        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $workOrder) {
            $workOrder = WorkOrder::whereKey($workOrder->getKey())->lockForUpdate()->firstOrFail();

            // Closed order → flash; whole pieces / over the plan → a target_qty
            // field error (ValidationException) the modal shows under the input.
            try {
                $this->workOrderService->assertCanCreateBatch($workOrder, (float) $request->input('target_qty'));
            } catch (\DomainException $e) {
                return back()->with('error', $e->getMessage())->withInput();
            }

            try {
                $lotNumber = $request->input('lot_number');

                if ($request->boolean('auto_lot') && ! $lotNumber) {
                    $lotNumber = $this->lotService->generateLot($workOrder->productType);
                }

                $this->workOrderService->createBatch(
                    $workOrder,
                    $request->input('target_qty'),
                    $request->input('workstation_id'),
                    $lotNumber,
                );

                return redirect()->route('operator.work-order.detail', $workOrder)
                    ->with('success', $lotNumber ? __('Batch created (LOT: :lot)', ['lot' => $lotNumber]) : __('Batch created'));
            } catch (\Illuminate\Validation\ValidationException $e) {
                throw $e;
            } catch (\Exception $e) {
                return back()->with('error', __('Failed to create batch: :error', ['error' => $e->getMessage()]))->withInput();
            }
        });
    }

    /**
     * Delete a batch nobody has started (#478): the way back from creating one
     * by mistake. Same people and line as creating it.
     */
    public function destroy(Request $request, Batch $batch)
    {
        $workOrder = $batch->workOrder;

        if (! $workOrder || ! app(OperatorWorkstationSelection::class)->servesWorkOrder($request, $workOrder)) {
            return back()->with('error', __('This work order does not belong to the selected line.'));
        }

        try {
            $this->workOrderService->deleteUntouchedBatch($batch, $request->user());
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('operator.work-order.detail', $workOrder)
            ->with('success', __('Batch #:number deleted.', ['number' => $batch->batch_number]));
    }

    public function confirmParameters(Request $request, Batch $batch)
    {
        $request->validate([
            'confirmation_type' => 'required|in:parameters,drying,custom',
            'value' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
        ]);

        try {
            if ($request->input('confirmation_type') === 'drying') {
                $this->confirmationService->confirmDrying($batch, $request->user(), (int) $request->input('value'));
            } else {
                $this->confirmationService->confirm($batch, $request->user(), $request->input('confirmation_type'), null, $request->input('notes'), $request->input('value'));
            }

            return back()->with('success', __('Process confirmed successfully.'));
        } catch (\RuntimeException|\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function qualityCheck(Request $request, Batch $batch)
    {
        $request->validate([
            'production_quantity' => 'nullable|numeric|min:0',
            'pallet_id' => 'nullable|integer|exists:pallets,id',
            'samples' => 'required|array|min:1',
            'samples.*.sample_number' => 'required|integer',
            'samples.*.parameter_name' => 'required|string',
            'samples.*.parameter_type' => 'required|in:measurement,pass_fail',
            'samples.*.value_numeric' => 'nullable|numeric',
            'samples.*.value_boolean' => 'nullable',
            'samples.*.is_passed' => 'nullable',
        ]);

        $samples = collect($request->input('samples'))->map(fn ($s) => [
            'sample_number' => $s['sample_number'],
            'parameter_name' => $s['parameter_name'],
            'parameter_type' => $s['parameter_type'],
            'value_numeric' => $s['value_numeric'] ?? null,
            'value_boolean' => isset($s['value_boolean']) ? (bool) $s['value_boolean'] : null,
            'is_passed' => isset($s['is_passed']) ? (bool) $s['is_passed'] : null,
        ])->toArray();

        // Optional pallet link (#106): the pallet must belong to the batch's work order.
        $pallet = null;
        if ($request->filled('pallet_id')) {
            $pallet = \App\Models\Pallet::find($request->input('pallet_id'));
            if ($pallet && $pallet->work_order_id !== $batch->work_order_id) {
                return back()->with('error', __('That pallet belongs to a different work order.'));
            }
        }

        try {
            $check = $this->qcService->performCheck($batch, $request->user(), $samples, $request->input('production_quantity'), null, null, $pallet);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with($check->all_passed ? 'success' : 'warning',
            $check->all_passed ? __('Quality check passed.') : __('Quality check recorded — some samples failed.'));
    }

    public function packagingChecklist(Request $request, Batch $batch)
    {
        $request->validate([
            'udi_readable' => 'required',
            'packaging_condition' => 'required',
            'labels_readable' => 'required',
            'label_matches_product' => 'required',
            'notes' => 'nullable|string',
        ]);

        try {
            $checklist = $this->checklistService->submit($batch, $request->user(), [
                'udi_readable' => $request->boolean('udi_readable'),
                'packaging_condition' => $request->boolean('packaging_condition'),
                'labels_readable' => $request->boolean('labels_readable'),
                'label_matches_product' => $request->boolean('label_matches_product'),
                'notes' => $request->input('notes'),
            ]);

            return back()->with($checklist->fresh()->all_passed ? 'success' : 'warning',
                $checklist->fresh()->all_passed ? __('Packaging checklist passed.') : __('Packaging checklist — some items failed.'));
        } catch (\RuntimeException|\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function release(Request $request, Batch $batch)
    {
        $request->validate([
            'release_type' => 'required|in:for_production,for_sale',
            'scrap_qty' => 'nullable|numeric|min:0',
        ]);

        if ($request->filled('scrap_qty')) {
            $batch->update(['scrap_qty' => $request->input('scrap_qty')]);
        }

        try {
            $released = $this->releaseService->release($batch, $request->user(), $request->input('release_type'));

            $msg = $released->expiry_date
                ? __('Batch released (LOT: :lot) — Expiry: :expiry', ['lot' => $released->lot_number, 'expiry' => $released->expiry_date->format('Y-m-d')])
                : __('Batch released (LOT: :lot)', ['lot' => $released->lot_number]);

            return back()->with('success', $msg);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}
