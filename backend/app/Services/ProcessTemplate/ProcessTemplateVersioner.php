<?php

namespace App\Services\ProcessTemplate;

use App\Models\ProcessTemplate;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * "New version" of a process template: the next version of the product's
 * routing as a full copy of an existing one — steps with their checklist
 * items, outputs, media and photos, the BOM and the quality-check templates.
 *
 * The copy starts inactive, so it can be edited before new orders use it;
 * orders already built on the source keep it. Files are copied on disk, never
 * shared: force-deleting one version's media deletes its file. The copy's
 * change history starts with one "Created from version N" entry instead of an
 * entry per copied row.
 */
class ProcessTemplateVersioner
{
    public function copy(ProcessTemplate $source, ?User $user = null): ProcessTemplate
    {
        $copiedFiles = [];

        try {
            return DB::transaction(function () use ($source, $user, &$copiedFiles) {
                // Serialise version numbering per product: two admins copying at
                // once must not both take max + 1. Versions in the trash count
                // too, or restoring one would clash with its reused number.
                ProcessTemplate::withTrashed()->where('product_type_id', $source->product_type_id)->lockForUpdate()->get(['id']);
                $next = self::nextVersion($source->product_type_id);

                $copy = TemplateHistory::muted(function () use ($source, $next, &$copiedFiles) {
                    $copy = $source->replicate(['version', 'is_active', 'copied_from_id']);
                    $copy->version = $next;
                    $copy->is_active = false;
                    $copy->copied_from_id = $source->id;
                    $copy->save();

                    $steps = $this->copySteps($source, $copy);
                    $this->copyStepRows($source->checklistItems()->get(), $copy, $steps);
                    $this->copyStepRows($source->outputs()->get(), $copy, $steps);
                    $this->copyStepRows($source->stepMedia()->get(), $copy, $steps, $copiedFiles);
                    $this->copyStepRows($source->photos()->get(), $copy, $steps, $copiedFiles, stepOptional: true);
                    foreach ($source->qualityCheckTemplates()->get() as $check) {
                        $row = $check->replicate(['process_template_id']);
                        $row->process_template_id = $copy->id;
                        $row->save();
                    }
                    $this->copyBom($source, $copy);

                    return $copy;
                });

                TemplateHistory::record($copy->id, 'process_template.created', null, [
                    'label' => $copy->name,
                    'step' => null,
                    'fields' => ['copied_from_version' => $source->version],
                ], $user?->id);

                return $copy;
            });
        } catch (\Throwable $e) {
            // Rolled back: the files copied for it would be orphans.
            Storage::delete($copiedFiles);
            throw $e;
        }
    }

    /** The number the product's next version gets, versions in the trash counted. */
    public static function nextVersion(int $productTypeId): int
    {
        return (int) ProcessTemplate::withTrashed()->where('product_type_id', $productTypeId)->max('version') + 1;
    }

    /**
     * Copy the BOM onto another template: each line onto the step with the same
     * number there, or onto the order as a whole when that step does not exist.
     */
    public function copyBom(ProcessTemplate $from, ProcessTemplate $to): void
    {
        $stepIds = $to->steps()->pluck('id', 'step_number');

        foreach ($from->bomItems()->with('templateStep')->get() as $item) {
            $copy = $item->replicate(['process_template_id', 'template_step_id']);
            $copy->process_template_id = $to->id;
            $copy->template_step_id = $item->templateStep ? ($stepIds[$item->templateStep->step_number] ?? null) : null;
            $copy->save();
        }
    }

    /** @return array<int, int> source step id => copied step id */
    private function copySteps(ProcessTemplate $source, ProcessTemplate $copy): array
    {
        $map = [];
        foreach ($source->steps()->orderBy('step_number')->get() as $step) {
            $row = $step->replicate(['process_template_id']);
            $row->process_template_id = $copy->id;
            $row->save();
            $map[$step->id] = $row->id;
        }

        return $map;
    }

    /**
     * Copy rows that hang off a step onto the copied steps. A row on a step that
     * was not copied (deleted) is left behind; a template-level row (photos)
     * keeps no step. Rows with a stored file get a copy of the file, and are
     * skipped when the file is missing.
     *
     * @param  iterable<\Illuminate\Database\Eloquent\Model>  $rows
     * @param  array<int, int>  $steps
     * @param  list<string>  $copiedFiles
     */
    private function copyStepRows(iterable $rows, ProcessTemplate $copy, array $steps, array &$copiedFiles = [], bool $stepOptional = false): void
    {
        foreach ($rows as $row) {
            $stepId = $row->template_step_id ? ($steps[$row->template_step_id] ?? null) : null;
            if ($stepId === null && ! ($stepOptional && $row->template_step_id === null)) {
                continue;
            }

            $new = $row->replicate(['process_template_id', 'template_step_id']);
            $new->process_template_id = $copy->id;
            $new->template_step_id = $stepId;

            if ($row->storage_path !== null) {
                $path = $this->copyFile($row->storage_path);
                if ($path === null) {
                    continue;
                }
                $copiedFiles[] = $path;
                $new->storage_path = $path;
            }

            $new->save();
        }
    }

    private function copyFile(string $path): ?string
    {
        if (! Storage::exists($path)) {
            Log::warning('Process template file missing; not copied into the new version', ['storage_path' => $path]);

            return null;
        }

        $directory = dirname($path);
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $target = ($directory === '.' ? '' : $directory.'/').Str::random(40).($extension !== '' ? '.'.$extension : '');
        Storage::copy($path, $target);

        return $target;
    }
}
