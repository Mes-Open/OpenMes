<?php

namespace App\Services\Schedule;

use App\Models\ProductType;
use App\Services\Material\MaterialAllocationService;
use App\Services\WorkOrder\WorkOrderService;
use App\Support\ConsistentRead;

/**
 * How much of each product there is material for. The same figures as the new
 * order form gives for one product, with the BOM its orders use by default.
 */
class ProducibleProductsService
{
    /** No quantity: there is no active process to take a BOM from. */
    public const REASON_NO_PROCESS = 'no_process';

    /** No quantity: the BOM is empty, or uses nothing. */
    public const REASON_NO_MATERIALS = 'no_materials';

    /** No quantity: the BOM has only other products, which aren't checked. */
    public const REASON_ONLY_PRODUCTS = 'only_products';

    /** No quantity: a material in the BOM has been deleted. */
    public const REASON_DELETED_MATERIAL = 'deleted_material';

    public function __construct(
        private readonly MaterialAllocationService $materials,
        private readonly PlannedMaterialService $planned,
        private readonly WorkOrderService $workOrders,
    ) {}

    /**
     * Every active product. Each is counted on its own: products can share
     * materials, so the quantities don't add up.
     *
     * @return list<array{id: int, code: string|null, name: string, unit_of_measure: string, from_stock: float|null, quantity: float|null, limited_by: array<string, mixed>|null, unchecked: list<string|null>, reason: string|null}>
     */
    public function all(): array
    {
        $products = ProductType::where('is_active', true)->orderBy('name')->orderBy('id')->get();
        $boms = $this->workOrders->defaultBoms($products->modelKeys());
        $decimals = $products->mapWithKeys(fn (ProductType $product) => [$product->id => $product->quantityDecimals()])->all();

        // Without a figure before the planned orders take theirs, a low one
        // after them looks wrong next to a full shelf.
        // What the plan claims and the stock it is taken from, read together.
        $figures = ConsistentRead::run(fn () => $this->materials->producibleEach(array_filter($boms, is_array(...)), $this->planned->claims(), $decimals));

        return $products->map(function (ProductType $product) use ($boms, $figures) {
            $figure = $figures[$product->id] ?? ['quantity' => null, 'from_stock' => null, 'limited_by' => null, 'unchecked' => []];

            return [
                'id' => $product->id,
                'code' => $product->code,
                'name' => $product->name,
                'unit_of_measure' => $product->unit_of_measure ?: 'pcs',
                ...$figure,
                'reason' => self::reason(array_key_exists($product->id, $boms), $boms[$product->id] ?? null, $figure),
            ];
        })->all();
    }

    /**
     * Why there is no quantity, or null when there is one.
     *
     * @param  list<array<string, mixed>>|null  $bom  null when a material in it has been deleted
     * @param  array{quantity: float|null, unchecked: list<string|null>}  $figure
     */
    public static function reason(bool $hasProcess, ?array $bom, array $figure): ?string
    {
        return match (true) {
            $figure['quantity'] !== null => null,
            ! $hasProcess => self::REASON_NO_PROCESS,
            $bom === null => self::REASON_DELETED_MATERIAL,
            $bom !== [] && count($figure['unchecked']) === count($bom) => self::REASON_ONLY_PRODUCTS,
            default => self::REASON_NO_MATERIALS,
        };
    }
}
