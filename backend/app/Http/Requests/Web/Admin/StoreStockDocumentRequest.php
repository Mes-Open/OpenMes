<?php

namespace App\Http\Requests\Web\Admin;

use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\StockDocument;
use App\Services\Material\LotPickingService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreStockDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(StockDocument::TYPES)],
            // Omitted = the default warehouse for the document's kind.
            'warehouse_id' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->whereNull('deleted_at')],
            'work_order_id' => ['nullable', 'integer', Rule::exists('work_orders', 'id')->whereNull('deleted_at')],
            'notes' => ['nullable', 'string', 'max:2000'],

            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.material_id' => ['nullable', 'integer', Rule::exists('materials', 'id')->whereNull('deleted_at')],
            'lines.*.product_type_id' => ['nullable', 'integer', Rule::exists('product_types', 'id')->whereNull('deleted_at')],
            'lines.*.material_lot_id' => ['nullable', 'integer', Rule::exists('material_lots', 'id')->whereNull('deleted_at')],
            'lines.*.lot_number' => ['nullable', 'string', 'max:100'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'lines.*.unit_of_measure' => ['nullable', 'string', 'max:20'],
            'lines.*.notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * Cross-field checks the per-field rules cannot express:
     *
     *  - a line must name the kind of item its document type moves (a material
     *    release with a product line would post nothing and look like a success),
     *  - and must NOT name the other kind, so a line can't be read two ways,
     *  - a lot must belong to the line's own material — otherwise a release could
     *    draw down an unrelated lot's quantity, which no later check would catch,
     *  - the same for a lot named only by its number, and an issue of a lot-tracked
     *    material must name a lot that exists (a receipt may bring a new one).
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $type = $this->input('type');

            if (! in_array($type, StockDocument::TYPES, true)) {
                return;
            }

            $expectsMaterial = in_array($type, [
                StockDocument::TYPE_MATERIAL_ISSUE,
                StockDocument::TYPE_MATERIAL_RECEIPT,
            ], true);

            $lines = (array) $this->input('lines', []);

            // One query for every lot referenced by the payload: lot id => material id.
            $lotOwners = MaterialLot::whereIn('id', self::idsIn($lines, 'material_lot_id'))
                ->pluck('material_id', 'id');
            // And for lots typed by number: lot number => material id.
            $numberOwners = MaterialLot::whereIn('lot_number', array_filter(array_map(
                fn ($line) => is_array($line) ? self::lotNumberOf($line) : '',
                $lines,
            )))->pluck('material_id', 'lot_number');
            // Typed numbers mean lots only for lot-tracked materials in a plant that
            // tracks lots; anywhere else the number is a note and is not checked.
            $lotTracked = app(LotPickingService::class)->isLotTrackingEnabled()
                ? Material::whereIn('id', self::idsIn($lines, 'material_id'))
                    ->where('tracking_type', 'batch')
                    ->pluck('id')
                    ->flip()
                : collect();
            // New numbers given on this document: number => material id of its first line.
            $numbersInPayload = [];

            foreach ($lines as $index => $line) {
                // A line that is not an object fails the per-field rules already.
                if (! is_array($line)) {
                    continue;
                }

                $field = $expectsMaterial ? 'material_id' : 'product_type_id';
                $forbidden = $expectsMaterial ? 'product_type_id' : 'material_id';

                if (empty($line[$field])) {
                    $validator->errors()->add(
                        "lines.{$index}.{$field}",
                        $expectsMaterial
                            ? __('Pick a material for this line.')
                            : __('Pick a product for this line.'),
                    );
                }

                if (! empty($line[$forbidden])) {
                    $validator->errors()->add(
                        "lines.{$index}.{$forbidden}",
                        $expectsMaterial
                            ? __('This document moves materials, not products.')
                            : __('This document moves products, not materials.'),
                    );
                }

                $lotId = is_scalar($line['material_lot_id'] ?? null) ? $line['material_lot_id'] : null;

                if (! $expectsMaterial && ! empty($lotId)) {
                    $validator->errors()->add(
                        "lines.{$index}.material_lot_id",
                        __('A product line cannot carry a material lot.'),
                    );

                    continue;
                }

                if (! empty($lotId) && isset($lotOwners[$lotId])
                    && (int) $lotOwners[$lotId] !== (int) ($line['material_id'] ?? 0)) {
                    $validator->errors()->add(
                        "lines.{$index}.material_lot_id",
                        __('That lot belongs to a different material.'),
                    );
                }

                $number = self::lotNumberOf($line);
                $materialId = is_scalar($line['material_id'] ?? null) ? (int) $line['material_id'] : 0;

                if (! $expectsMaterial || ! empty($lotId) || $number === '' || ! isset($lotTracked[$materialId])) {
                    continue;
                }

                if (isset($numberOwners[$number]) && (int) $numberOwners[$number] !== $materialId) {
                    $validator->errors()->add(
                        "lines.{$index}.lot_number",
                        __('That lot belongs to a different material.'),
                    );
                } elseif (! isset($numberOwners[$number]) && $type === StockDocument::TYPE_MATERIAL_ISSUE) {
                    $validator->errors()->add(
                        "lines.{$index}.lot_number",
                        __('There is no lot with this number for this material.'),
                    );
                } elseif (! isset($numberOwners[$number])
                    && ($numbersInPayload[$number] ??= $materialId) !== $materialId) {
                    $validator->errors()->add(
                        "lines.{$index}.lot_number",
                        __('Another line gives this lot number to a different material.'),
                    );
                }
            }
        });
    }

    /**
     * The ids a column of the lines names. Values that are not scalars are the
     * `integer` rule's to report; passed on, they would fail the query with a 500.
     *
     * @param  array<int|string, mixed>  $lines
     * @return array<int, int|string>
     */
    private static function idsIn(array $lines, string $column): array
    {
        return array_values(array_filter(
            array_column(array_filter($lines, 'is_array'), $column),
            fn ($id) => is_scalar($id) && $id !== '' && $id !== false,
        ));
    }

    /**
     * The typed lot number of a line, '' when there is none. A value that is not a
     * string is the `string` rule's to report as a 422; casting an array here would
     * fail the request with a 500 instead.
     *
     * @param  array<string, mixed>  $line
     */
    private static function lotNumberOf(array $line): string
    {
        $number = $line['lot_number'] ?? '';

        return is_string($number) ? trim($number) : '';
    }
}
