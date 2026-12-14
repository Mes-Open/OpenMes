<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Web\ProducibleQuantityRequest;
use App\Models\ProductType;
use App\Services\Material\MaterialAllocationService;
use App\Services\Schedule\PlannedMaterialService;
use App\Services\Schedule\ProducibleProductsService;
use App\Services\WorkOrder\WorkOrderService;
use App\Support\ConsistentRead;
use Illuminate\Http\JsonResponse;

/**
 * How much of a product there is material for, once the planned orders have
 * taken theirs. Read by the new work order form.
 */
class ProducibleQuantityController extends Controller
{
    public function __invoke(
        ProducibleQuantityRequest $request,
        WorkOrderService $workOrders,
        MaterialAllocationService $materials,
        PlannedMaterialService $planned,
    ): JsonResponse {
        $product = ProductType::findOrFail($request->validated('product_type_id'));

        // The BOM the order would be created with, so the two always agree.
        ['process' => $hasProcess, 'bom' => $bom] = $workOrders->chosenBom($product->id, $request->validated('bom_template_ids') ?? []);
        // What the plan claims and the stock it is taken from, read together.
        $figure = $bom === null ? null : ConsistentRead::run(
            fn () => $materials->producibleEach([$bom], $planned->claims(), [$product->quantityDecimals()])[0],
        );
        $figure ??= ['quantity' => null, 'limited_by' => null, 'unchecked' => []];

        // How much can be made, beside the stock it is made from, is the recipe's
        // ratio: not for a role kept from the recipe (#344).
        if (! \App\Support\RecipeVisibility::canSee()) {
            return response()->json(['data' => ['recipe_hidden' => true]]);
        }

        return response()->json(['data' => [
            // Null without a BOM that names materials: none limits it.
            'quantity' => $figure['quantity'],
            'unit_of_measure' => $product->unit_of_measure ?: 'pcs',
            'limited_by' => $figure['limited_by'],
            // Lines for another product, which limit nothing.
            'unchecked' => $figure['unchecked'],
            // Why there is no quantity, as on Schedule → What we can make.
            'reason' => ProducibleProductsService::reason($hasProcess, $bom, $figure),
        ]]);
    }
}
