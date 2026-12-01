<?php

namespace App\Services\Schedule;

use App\Models\ProductType;
use App\Services\Material\MaterialAllocationService;
use App\Services\WorkOrder\WorkOrderService;

/**
 * How much of each product there is material for. The same figures as the new
 * order form gives for one product, with the BOM its orders use by default.
 */
class ProducibleProductsService
{
    /** Why there is no quantity: no materials in the BOM, or one has been deleted. */
    public const REASON_NO_MATERIALS = 'no_materials';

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
     * @return list<array{id: int, code: string|null, name: string, unit_of_measure: string, from_stock: float|null, quantity: float|null, limited_by: array<string, mixed>|null, reason: string|null}>
     */
    public function all(): array
    {
        $products = ProductType::where('is_active', true)->orderBy('name')->orderBy('id')->get();
        $boms = $this->workOrders->defaultBoms($products->modelKeys());
        $readable = array_filter($boms);
        $decimals = $products->mapWithKeys(fn (ProductType $product) => [$product->id => $product->quantityDecimals()])->all();

        $fromStock = $this->materials->producibleEach($readable, [], $decimals);
        $afterPlan = $this->materials->producibleEach($readable, $this->planned->claims(), $decimals);

        return $products->map(fn (ProductType $product) => [
            'id' => $product->id,
            'code' => $product->code,
            'name' => $product->name,
            'unit_of_measure' => $product->unit_of_measure ?: 'pcs',
            // Before planned orders take theirs: without it, a low figure
            // looks wrong next to a full shelf.
            'from_stock' => $fromStock[$product->id]['quantity'] ?? null,
            'quantity' => $afterPlan[$product->id]['quantity'] ?? null,
            'limited_by' => $afterPlan[$product->id]['limited_by'] ?? null,
            'reason' => match (true) {
                isset($afterPlan[$product->id]) => null,
                array_key_exists($product->id, $boms) && $boms[$product->id] === null => self::REASON_DELETED_MATERIAL,
                default => self::REASON_NO_MATERIALS,
            },
        ])->all();
    }
}
