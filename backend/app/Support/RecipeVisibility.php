<?php

namespace App\Support;

use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Permission;

/**
 * Who may read a recipe: the quantities and proportions of a product's
 * materials (#344). A plant that keeps its formula confidential takes the
 * permission away from a role in Settings → Access; its users still run the
 * order — which material, at which step, from which lot — without the numbers.
 *
 * The numbers are removed on the server, before anything leaves for the
 * browser: hiding a section in React would still ship the recipe in the page
 * data. The production code itself keeps reading the full recipe (allocation,
 * consumption), so nothing about how an order is produced changes.
 *
 * Until the permission exists (a database the roles seeder has not run on) the
 * recipe stays visible, as it always was.
 */
final class RecipeVisibility
{
    public const PERMISSION = 'recipe.view';

    /**
     * Quantity fields of a BOM line — the recipe arithmetic. The basis a line
     * counts per (`per`: unit, carton, pallet) stays: it says how the material is
     * used, not how much of it.
     */
    public const BOM_QUANTITY_KEYS = ['quantity_per_unit', 'quantity_per_basis', 'scrap_percentage'];

    /** Quantities of material allocated to, picked for or consumed by an order. */
    public const ALLOCATION_KEYS = ['allocated_qty', 'consumed_qty', 'scrap_qty', 'returned_qty', 'picked_qty', 'qty', 'required_qty', 'per_unit_qty'];

    /** May this user (default: the signed-in one) read recipe quantities? */
    public static function canSee(?User $user = null): bool
    {
        $user ??= Auth::user();
        if (! $user instanceof User) {
            return true; // no user (console, queue): internal, nothing is shown
        }

        // Once per request (Octane and the test suite flush once() between them).
        if (! once(fn () => Permission::where('name', self::PERMISSION)->exists())) {
            return true;
        }

        return $user->hasPermissionTo(self::PERMISSION);
    }

    /**
     * A process snapshot without the quantities of its BOM lines: what, where
     * and how it is tracked stays, how much does not.
     *
     * @param  array<string, mixed>|null  $snapshot
     * @return array<string, mixed>|null
     */
    public static function withoutQuantities(?array $snapshot): ?array
    {
        if (! is_array($snapshot) || ! isset($snapshot['bom']) || ! is_array($snapshot['bom'])) {
            return $snapshot;
        }

        $snapshot['bom'] = array_map(
            fn ($line) => is_array($line) ? array_diff_key($line, array_flip(self::BOM_QUANTITY_KEYS)) : $line,
            $snapshot['bom'],
        );

        return $snapshot;
    }

    /**
     * The process snapshot as the signed-in user may see it.
     *
     * @param  array<string, mixed>|null  $snapshot
     * @return array<string, mixed>|null
     */
    public static function snapshotForViewer(?array $snapshot): ?array
    {
        return self::canSee() ? $snapshot : self::withoutQuantities($snapshot);
    }

    /**
     * Rows (and their nested lists, e.g. picked lots) without allocation and
     * BOM quantities when the signed-in user may not read the recipe.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function allocationRows(array $rows): array
    {
        if (self::canSee()) {
            return $rows;
        }

        $strip = function ($row) use (&$strip) {
            if (! is_array($row)) {
                return $row;
            }
            $row = array_diff_key($row, array_flip([...self::ALLOCATION_KEYS, ...self::BOM_QUANTITY_KEYS]));
            foreach ($row as $key => $value) {
                if ($value instanceof Arrayable) {
                    $value = $row[$key] = $value->toArray();
                }
                if (is_array($value) && array_is_list($value)) {
                    $row[$key] = array_map($strip, $value);
                }
            }

            return $row;
        };

        return array_map($strip, $rows);
    }

    /**
     * Steps of the packing station, each with its materials stripped as
     * allocationRows() strips them; the step itself (order, batch, progress) stays.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return list<array<string, mixed>>
     */
    public static function packingSteps(array $steps): array
    {
        if (self::canSee()) {
            return $steps;
        }

        return array_map(fn ($step) => ['materials' => self::allocationRows($step['materials'] ?? [])] + $step, $steps);
    }

    /** Stock movements production writes: the amount is the recipe times the quantity made. */
    public const PRODUCTION_MOVEMENT_SOURCES = [StockMovement::SOURCE_BATCH, StockMovement::SOURCE_BATCH_STEP, StockMovement::SOURCE_PALLET];

    /**
     * Stock movement rows without the amount and the running balance of the
     * movements production wrote, when the signed-in user may not read the
     * recipe: allocating 25 kg to a batch of 10 says 2.5 kg a piece, and two
     * balances in a row say the same. Receipts, adjustments and documents keep
     * their numbers.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function movementRows(array $rows): array
    {
        if (self::canSee()) {
            return $rows;
        }

        return array_map(
            fn ($row) => in_array($row['source_type'] ?? null, self::PRODUCTION_MOVEMENT_SOURCES, true)
                ? array_diff_key($row, array_flip(['quantity', 'balance_after']))
                : $row,
            $rows,
        );
    }

    /**
     * Drop the given keys from every row (material lines, shortages, picks).
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $keys
     * @return list<array<string, mixed>>
     */
    public static function stripKeys(array $rows, array $keys): array
    {
        return array_map(fn ($row) => is_array($row) ? array_diff_key($row, array_flip($keys)) : $row, $rows);
    }

    /** Fields of a material row that restate the recipe: what is needed, what is missing, what it costs. */
    public const MATERIAL_ROW_KEYS = ['required_qty', 'missing_qty', 'estimated_cost', 'need', 'have', 'missing'];

    /**
     * Material rows (previews, shortages, the order's material list) without
     * the recipe figures when the signed-in user may not read them. Stock on
     * hand and whether the material is short stay: they are the store's, not
     * the recipe's.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function materialRows(array $rows): array
    {
        return self::canSee() ? $rows : self::stripKeys($rows, self::MATERIAL_ROW_KEYS);
    }

    /**
     * A lot-pick preview (MaterialAllocationService::pickPreviewForStep) for the
     * signed-in user: without the required quantity and the proposed split when
     * they may not read the recipe. Only the first proposed lot stays — the
     * strategy's first choice, whatever the need — since how many lots the
     * proposal runs to, beside their stock, would bound the quantity. The server
     * fills the chosen lots when the step starts.
     *
     * @param  list<array<string, mixed>>  $materials
     * @return list<array<string, mixed>>
     */
    public static function pickPreview(array $materials): array
    {
        if (self::canSee()) {
            return $materials;
        }

        return array_map(function ($m) {
            unset($m['required_qty']);
            $first = $m['proposed'][0] ?? null;
            $m['proposed'] = $first ? [['material_lot_id' => $first['material_lot_id']]] : [];
            $m['recipe_hidden'] = true;

            return $m;
        }, $materials);
    }

    /**
     * The permission as an option of the Settings → Access matrix.
     *
     * @return list<array{key: string, label: string, description: string, group: string}>
     */
    public static function options(): array
    {
        return [[
            'key' => self::PERMISSION,
            'label' => 'See recipe quantities',
            'description' => 'Quantities and proportions of materials on orders, lot picks and material lists. Without it the order still shows which material, at which step and from which lot.',
            'group' => 'recipe',
        ]];
    }
}
