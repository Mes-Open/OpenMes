<?php

namespace App\Services\Warehouse;

use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\Material\LotPickingService;
use App\Services\Material\StockMovementService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Owns the lifecycle of a stock document (#212): create as draft, post, cancel.
 *
 * Posting is the only thing that moves stock. It is deliberately concentrated
 * here so every path — manual UI entry, ERP import, automatic generation from a
 * work order — produces the same three effects:
 *
 *   1. the per-warehouse balance in warehouse_stocks moves,
 *   2. for material lines, materials.stock_quantity and the stock_movements
 *      ledger move through StockMovementService (the single entry point for
 *      material stock), and the material lot's available quantity follows,
 *   3. the document becomes immutable (posted).
 *
 * Cancelling a posted document reverses all of it, so a mis-posted release can
 * be undone without editing balances by hand.
 */
class StockDocumentService
{
    /** How many times a generated document number is retried on a collision. */
    private const NUMBER_ATTEMPTS = 5;

    public function __construct(
        private StockMovementService $stockMovements,
        private WarehouseStockService $warehouseStock,
    ) {}

    /**
     * Create a draft document with its lines.
     *
     * @param  array<string, mixed>  $attributes  document columns; `lines` holds the line rows
     */
    public function createDraft(array $attributes, ?User $user = null): StockDocument
    {
        $lines = $attributes['lines'] ?? [];
        unset($attributes['lines']);

        if ($lines === []) {
            throw ValidationException::withMessages([
                'lines' => __('A stock document needs at least one line.'),
            ]);
        }

        $type = $attributes['type'];
        $warehouse = $this->resolveWarehouse($attributes['warehouse_id'] ?? null, $type);

        // A generated number can collide with a concurrent create; the partial
        // unique index catches it and the next attempt reads the new high-water
        // mark. An explicitly supplied number is the caller's to own, so a clash
        // there is a real error and is not retried.
        $attempts = isset($attributes['document_no']) ? 1 : self::NUMBER_ATTEMPTS;

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(function () use ($attributes, $lines, $type, $warehouse, $user) {
                    $document = StockDocument::create([
                        ...$attributes,
                        'warehouse_id' => $warehouse->id,
                        'document_no' => $attributes['document_no'] ?? $this->nextDocumentNumber($type),
                        'status' => StockDocument::STATUS_DRAFT,
                        'created_by_id' => $attributes['created_by_id'] ?? $user?->id,
                    ]);

                    foreach (array_values($lines) as $index => $line) {
                        $document->lines()->create([
                            ...$this->normaliseLine($line, $document),
                            'sort_order' => $line['sort_order'] ?? $index,
                        ]);
                    }

                    return $document->load('lines');
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= $attempts) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Apply a draft document to stock. Idempotent by status: a document that is
     * already posted is returned untouched rather than double-counted.
     */
    public function post(StockDocument $document, ?User $user = null): StockDocument
    {
        return DB::transaction(function () use ($document, $user) {
            // Re-read under a row lock and only then judge the status: checking it
            // outside the transaction lets two concurrent posts both pass the guard
            // and apply the same lines twice.
            $locked = StockDocument::where('id', $document->getKey())->lockForUpdate()->first();

            if (! $locked) {
                throw ValidationException::withMessages([
                    'status' => __('That item was already removed.'),
                ]);
            }

            if ($locked->isPosted()) {
                return $locked;
            }

            if (! $locked->isDraft()) {
                throw ValidationException::withMessages([
                    'status' => __('Only a draft document can be posted.'),
                ]);
            }

            $document = $locked;
            $document->load('lines');

            if ($document->lines->isEmpty()) {
                throw ValidationException::withMessages([
                    'lines' => __('A stock document needs at least one line.'),
                ]);
            }

            $this->lockLotNumbers($document);

            foreach ($document->lines as $line) {
                $this->applyLine($document, $line, reverse: false, user: $user);
            }

            $document->update([
                'status' => StockDocument::STATUS_POSTED,
                'posted_at' => now(),
                'posted_by_id' => $user?->id,
            ]);

            return $document->refresh();
        });
    }

    /**
     * Reverse a posted document. A draft is cancelled without touching stock
     * (nothing was applied yet).
     */
    public function cancel(StockDocument $document, ?User $user = null, ?string $reason = null): StockDocument
    {
        return DB::transaction(function () use ($document, $user, $reason) {
            // Same reason as post(): the status decides whether stock is reversed,
            // so it must be read under the lock that guards the reversal.
            $locked = StockDocument::where('id', $document->getKey())->lockForUpdate()->first();

            if (! $locked) {
                throw ValidationException::withMessages([
                    'status' => __('That item was already removed.'),
                ]);
            }

            if ($locked->status === StockDocument::STATUS_CANCELLED) {
                return $locked;
            }

            $document = $locked;

            if ($document->isPosted()) {
                $document->load('lines');

                foreach ($document->lines as $line) {
                    $this->applyLine($document, $line, reverse: true, user: $user);
                }
            }

            $document->update([
                'status' => StockDocument::STATUS_CANCELLED,
                'notes' => $reason
                    ? trim(($document->notes ? $document->notes."\n" : '').__('Cancelled: ').$reason)
                    : $document->notes,
            ]);

            return $document->refresh();
        });
    }

    /**
     * Record that the ERP has booked its own counterpart of this document, so
     * the export endpoint stops offering it.
     */
    public function acknowledge(StockDocument $document, ?string $erpReference = null): StockDocument
    {
        $document->update([
            'erp_reference' => $erpReference ?? $document->erp_reference,
            'erp_synced_at' => now(),
        ]);

        return $document->refresh();
    }

    /**
     * Next free document number for a type: TYPE-PREFIX/YYYY/NNNN, sequential
     * per year. Two concurrent creates can compute the same number; the partial
     * unique index on (document_no, tenant) rejects the loser and createDraft()
     * retries it (see NUMBER_ATTEMPTS).
     */
    public function nextDocumentNumber(string $type): string
    {
        $prefix = match ($type) {
            StockDocument::TYPE_MATERIAL_ISSUE => 'MI',
            StockDocument::TYPE_MATERIAL_RECEIPT => 'MR',
            StockDocument::TYPE_PRODUCT_RECEIPT => 'PR',
            StockDocument::TYPE_PRODUCT_ISSUE => 'PI',
            default => 'SD',
        };

        $year = now()->year;
        $pattern = "{$prefix}/{$year}/%";

        $last = StockDocument::withTrashed()
            ->where('type', $type)
            ->where('document_no', 'like', $pattern)
            ->orderByDesc('id')
            ->value('document_no');

        $sequence = $last ? ((int) substr($last, strrpos($last, '/') + 1)) + 1 : 1;

        return sprintf('%s/%d/%04d', $prefix, $year, $sequence);
    }

    /**
     * Move one line's quantity in every place stock is tracked.
     *
     * `reverse` flips the sign, which is all a cancellation needs.
     */
    private function applyLine(StockDocument $document, $line, bool $reverse, ?User $user): void
    {
        // The shop floor already took this quantity off the lot, the location and
        // the plant-wide stock when it consumed it. The line documents that for the
        // warehouse and the ERP; moving stock again would count it twice, and a
        // correction of it belongs to the consumption, not to this document.
        if ($line->booked_at_source) {
            return;
        }

        $signed = $document->direction() * (float) $line->quantity * ($reverse ? -1 : 1);

        $material = $document->isMaterialDocument() && $line->material_id !== null
            ? Material::find($line->material_id)
            : null;

        // A cancellation reverses the lot the posting linked, so it resolves nothing.
        if ($material && ! $reverse) {
            $this->linkLotByNumber($document, $line, $material, $user);
        }

        // The lot row before any balance or the material: the order a lot named by its
        // number is locked in, so a posting that names the lot by id, or a cancellation,
        // cannot deadlock with it. adjustLot() re-reads the row under this same lock.
        if ($material && $line->material_lot_id !== null) {
            MaterialLot::whereKey($line->material_lot_id)->lockForUpdate()->first();
        }

        // Before anything moves: an issue the stock cannot cover is refused here, not
        // rolled back after the balances have already been written.
        if ($material) {
            $this->guardNegativeStock($document, $material, $signed);
        }

        $this->adjustWarehouseStock($document, $line, $signed);

        if (! $material) {
            return;
        }

        // materials.stock_quantity + the stock_movements ledger. The movement
        // type mirrors the direction so the ledger reads the same as a shop-floor
        // consumption or an inbound receipt.
        $this->stockMovements->record(
            material: $material,
            movementType: $signed < 0 ? StockMovement::TYPE_CONSUME : StockMovement::TYPE_RECEIPT,
            signedQuantity: $signed,
            user: $user,
            sourceType: StockMovement::SOURCE_STOCK_DOCUMENT,
            sourceId: $document->id,
            reason: $document->document_no,
            warehouseId: $document->warehouse_id,
        );

        if ($line->material_lot_id !== null) {
            $this->adjustLot($line->material_lot_id, $signed, (int) $line->material_id);
        }
    }

    /**
     * Move the (warehouse, item[, lot]) balance, creating the row on first use.
     * Lot-tracked material lines keep both a lot row and the warehouse total for
     * that material, so a per-material view does not have to sum lots.
     */
    private function adjustWarehouseStock(StockDocument $document, $line, float $signed): void
    {
        $isMaterial = $document->isMaterialDocument();

        $keys = [
            'warehouse_id' => $document->warehouse_id,
            'material_id' => $isMaterial ? $line->material_id : null,
            'product_type_id' => $isMaterial ? null : $line->product_type_id,
        ];

        try {
            if ($isMaterial && $line->material_lot_id !== null) {
                // The material total first, then the lot's row: the order the shop floor
                // and guardLotIssue() lock them in, so two postings cannot deadlock.
                $this->warehouseStock->lockOrCreate([...$keys, 'material_lot_id' => null], $line->unit_of_measure);

                $this->warehouseStock->adjust(
                    [...$keys, 'material_lot_id' => $line->material_lot_id],
                    $signed,
                    $line->unit_of_measure,
                );
            }

            $this->warehouseStock->adjust([...$keys, 'material_lot_id' => null], $signed, $line->unit_of_measure);
        } catch (\RuntimeException) {
            // The shared service is used by non-HTTP callers too, so it reports a
            // plain runtime failure; posting turns it back into a form error.
            throw ValidationException::withMessages([
                'lines' => __('Could not read the stock balance to update. Try again.'),
            ]);
        }
    }

    /**
     * Turn a typed lot number into the lot the line moves.
     *
     * The document form names a lot by its number, not its id. Left at that, a
     * receipt raised the material's stock while its lot stayed empty (or never
     * existed), so a lot-tracked material had stock nobody could pick and that no
     * lot accounted for. Now the number is looked up; a receipt creates the lot it
     * brings in, as an import or a semi-finished receipt does, and an issue must
     * name a released lot that holds the quantity at this warehouse. Without lots
     * (on the material or in the plant) the number stays a note, as it always was.
     */
    private function linkLotByNumber(StockDocument $document, $line, Material $material, ?User $user): void
    {
        $number = trim((string) $line->lot_number);

        if ($line->material_lot_id !== null || $number === '' || $material->tracking_type !== 'batch'
            || ! app(LotPickingService::class)->isLotTrackingEnabled()) {
            return;
        }

        $lot = $this->lotNumbered($document, $number);
        $isIssue = $document->direction() < 0;

        if (! $lot && $isIssue) {
            throw ValidationException::withMessages([
                'lines' => __('There is no lot :lot of :material to issue.', ['lot' => $number, 'material' => $material->code]),
            ]);
        }

        $lot ??= $this->createLotFor($document, $line, $material, $number, $user);

        if ((int) $lot->material_id !== (int) $material->id) {
            throw ValidationException::withMessages([
                'lines' => __('Lot :lot belongs to another material, not :material.', ['lot' => $number, 'material' => $material->code]),
            ]);
        }

        if ($isIssue) {
            $this->guardLotIssue($document, $lot, (float) $line->quantity);
        }

        $line->material_lot_id = $lot->id;
        $line->save();
    }

    /**
     * Serialise the postings that resolve the same lot numbers, until the transaction
     * ends.
     *
     * The unique index on (lot_number, tenant_id) cannot stop two concurrent receipts
     * of a new number from both creating it on an install without tenants: PostgreSQL
     * treats NULL tenant ids as distinct. With these locks the second posting waits,
     * then finds the first one's lot. All of a document's numbers are locked before
     * any line moves, in sorted order, so two documents naming the same numbers in a
     * different order cannot deadlock. Elsewhere (SQLite in tests) the index alone
     * decides.
     */
    private function lockLotNumbers(StockDocument $document): void
    {
        if (DB::getDriverName() !== 'pgsql' || ! $document->isMaterialDocument()) {
            return;
        }

        $numbers = $document->lines
            ->filter(fn ($line) => $line->material_lot_id === null)
            ->map(fn ($line) => trim((string) $line->lot_number))
            ->filter(fn (string $number) => $number !== '')
            ->unique()
            ->sort()
            ->values();

        foreach ($numbers as $number) {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [
                'material-lot-number:'.($document->tenant_id ?? 0).':'.$number,
            ]);
        }
    }

    /** The lot with this number; numbers are unique per tenant, across materials. */
    private function lotNumbered(StockDocument $document, string $number): ?MaterialLot
    {
        return MaterialLot::where('lot_number', $number)
            ->where('tenant_id', $document->tenant_id)
            ->lockForUpdate()
            ->first();
    }

    /**
     * The lot a receipt brings in, empty until adjustLot() books the line into it.
     * Two receipts of the same new lot can race to create it: the loser re-reads
     * the winner's lot. The savepoint keeps the posting's transaction usable after
     * the unique index refuses the second insert.
     */
    private function createLotFor(StockDocument $document, $line, Material $material, string $number, ?User $user): MaterialLot
    {
        try {
            return DB::transaction(fn () => MaterialLot::create([
                'tenant_id' => $document->tenant_id,
                'material_id' => $material->id,
                'warehouse_id' => $document->warehouse_id,
                'lot_number' => $number,
                'unit_of_measure' => $line->unit_of_measure ?: ($material->unit_of_measure ?? 'pcs'),
                'quantity_received' => (float) $line->quantity,
                'quantity_available' => 0,
                'received_at' => now(),
                'status' => MaterialLot::STATUS_RELEASED,
                'created_by_id' => $user?->id,
            ]));
        } catch (UniqueConstraintViolationException) {
            return $this->lotNumbered($document, $number)
                ?? throw ValidationException::withMessages([
                    'lines' => __('Could not create lot :lot. Try again.', ['lot' => $number]),
                ]);
        }
    }

    /**
     * An issue may only draw a released lot, no more than it holds, and no more than
     * it holds in the warehouse the document issues from. adjustLot() would otherwise
     * clamp the lot at zero and the shortfall would vanish from its trail, and a lot
     * split across warehouses could be overdrawn in one of them.
     */
    private function guardLotIssue(StockDocument $document, MaterialLot $lot, float $quantity): void
    {
        if ($lot->status !== MaterialLot::STATUS_RELEASED) {
            throw ValidationException::withMessages([
                'lines' => __('Lot :lot is not released, so it cannot be issued.', ['lot' => $lot->lot_number]),
            ]);
        }

        if ($quantity > (float) $lot->quantity_available + 0.00005) {
            throw ValidationException::withMessages([
                'lines' => __('Lot :lot holds only :available.', ['lot' => $lot->lot_number, 'available' => (float) $lot->quantity_available]),
            ]);
        }

        // The material total first, then the lot's row: the order the shop floor locks
        // them in, so the two cannot deadlock. Both locks last until the posting ends,
        // so a concurrent issue cannot spend the balance between this check and the move.
        $this->warehouseStock->lockOrCreate([
            'warehouse_id' => $document->warehouse_id,
            'material_id' => $lot->material_id,
        ]);

        $here = WarehouseStock::where('warehouse_id', $document->warehouse_id)
            ->where('material_id', $lot->material_id)
            ->whereNull('product_type_id')
            ->where('material_lot_id', $lot->id)
            ->lockForUpdate()
            ->first();

        // What the lot holds here, plus whatever of it no warehouse balance accounts
        // for. A lot from before per-warehouse lot stock has no balance row, or only
        // the negative ones its issues left, and that remainder can only be where the
        // lot itself says it is (or anywhere, when it says nowhere). Only positive rows
        // place stock: a negative row is unplaced stock already issued, which
        // quantity_available has already dropped by.
        //
        // The other warehouses' rows are read without a lock: document postings of this
        // lot are serialised by its row lock, and only a concurrent shop-floor
        // consumption elsewhere can move them, which at worst makes this figure stale.
        $placed = (float) WarehouseStock::where('material_lot_id', $lot->id)
            ->where('quantity', '>', 0)
            ->sum('quantity');
        $unplaced = max(0.0, (float) $lot->quantity_available - $placed);
        $belongsHere = $lot->warehouse_id === null || (int) $lot->warehouse_id === (int) $document->warehouse_id;
        $heldHere = max(0.0, (float) ($here?->quantity ?? 0)) + ($belongsHere ? $unplaced : 0.0);

        if ($heldHere <= 0.00005) {
            throw ValidationException::withMessages([
                'lines' => __('Lot :lot is stored in another warehouse.', ['lot' => $lot->lot_number]),
            ]);
        }

        if ($quantity > $heldHere + 0.00005) {
            throw ValidationException::withMessages([
                'lines' => __('Lot :lot holds only :available at :warehouse.', [
                    'lot' => $lot->lot_number,
                    'available' => round($heldHere, 4),
                    'warehouse' => $document->warehouse?->code ?? $document->warehouse_id,
                ]),
            ]);
        }
    }

    /** Keep the lot's remaining quantity in step with what was issued/returned. */
    private function adjustLot(int $lotId, float $signed, int $materialId): void
    {
        $lot = MaterialLot::where('id', $lotId)->lockForUpdate()->first();

        // A lot belonging to another material is not this line's stock to move —
        // the form request rejects it, and a payload assembled elsewhere must not
        // slip past that.
        if (! $lot || (int) $lot->material_id !== $materialId) {
            return;
        }

        $lot->quantity_available = max(0, round((float) $lot->quantity_available + $signed, 4));

        // A lot never holds more than was received into it. A lot registered ahead of
        // its goods (by hand, an inspection, a semi-finished order) already counts the
        // receipt that fills it, so the receipt is not added on top; stock beyond that
        // figure raises it, as an ERP lot import does. Without a record of which
        // posting raised it, a cancellation leaves it where it is.
        if ($signed > 0 && (float) $lot->quantity_available > (float) $lot->quantity_received) {
            $lot->quantity_received = $lot->quantity_available;
        }

        // A lot drained by an issue is consumed; returning stock to an emptied
        // lot makes it usable again.
        if ($lot->quantity_available <= 0 && $lot->status === MaterialLot::STATUS_RELEASED) {
            $lot->status = MaterialLot::STATUS_CONSUMED;
        } elseif ($lot->quantity_available > 0 && $lot->status === MaterialLot::STATUS_CONSUMED) {
            $lot->status = MaterialLot::STATUS_RELEASED;
        }

        $lot->save();
    }

    /**
     * Honour the system-wide "block negative stock" setting, the same switch the
     * material allocation and shop-floor consumption paths respect.
     *
     * Both views of the stock are checked, because either can be the short one: the
     * plant may hold plenty of a material while the warehouse this document issues
     * from holds none of it.
     */
    private function guardNegativeStock(StockDocument $document, Material $material, float $signed): void
    {
        if ($signed >= 0 || ! $this->warehouseStock->blocksNegativeStock()) {
            return;
        }

        // Locked, not just read: the lock is held for the rest of this transaction, so
        // the balance cannot be spent by a concurrent posting between the check here
        // and the move that follows it.
        $balance = $this->warehouseStock->lockOrCreate([
            'warehouse_id' => $document->warehouse_id,
            'material_id' => $material->id,
        ]);

        if ((float) $balance->quantity + $signed < 0) {
            throw ValidationException::withMessages([
                'lines' => __('Posting would drive :material below zero at :warehouse (:available available).', [
                    'material' => $material->code,
                    'warehouse' => $document->warehouse?->code ?? $document->warehouse_id,
                    'available' => (float) $balance->quantity,
                ]),
            ]);
        }

        if ((float) $material->stock_quantity + $signed < 0) {
            throw ValidationException::withMessages([
                'lines' => __('Posting would drive :material below zero stock (:available available).', [
                    'material' => $material->code,
                    'available' => (float) $material->stock_quantity,
                ]),
            ]);
        }
    }

    /**
     * Coerce a submitted line into the columns its document type uses, so a
     * product line can never smuggle in a material id (and vice versa).
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function normaliseLine(array $line, StockDocument $document): array
    {
        $isMaterial = $document->isMaterialDocument();

        return [
            'material_id' => $isMaterial ? ($line['material_id'] ?? null) : null,
            'product_type_id' => $isMaterial ? null : ($line['product_type_id'] ?? null),
            'material_lot_id' => $isMaterial ? ($line['material_lot_id'] ?? null) : null,
            'lot_number' => $line['lot_number'] ?? null,
            'quantity' => abs((float) ($line['quantity'] ?? 0)),
            'unit_of_measure' => $line['unit_of_measure'] ?? null,
            'booked_at_source' => $isMaterial && (bool) ($line['booked_at_source'] ?? false),
            'notes' => $line['notes'] ?? null,
        ];
    }

    /**
     * Resolve the warehouse to post against, falling back to the default for the
     * document's kind. Fails loudly rather than silently posting to the wrong
     * kind of warehouse.
     */
    private function resolveWarehouse(?int $warehouseId, string $type): Warehouse
    {
        $kind = StockDocument::warehouseKindFor($type);

        $warehouse = $warehouseId
            ? Warehouse::find($warehouseId)
            : Warehouse::resolveDefault($kind);

        if (! $warehouse) {
            throw ValidationException::withMessages([
                'warehouse_id' => __('No warehouse is configured for this document type.'),
            ]);
        }

        $accepts = $kind === Warehouse::KIND_FINISHED_GOODS
            ? $warehouse->acceptsProducts()
            : $warehouse->acceptsMaterials();

        if (! $accepts) {
            throw ValidationException::withMessages([
                'warehouse_id' => __('Warehouse :code cannot hold this kind of item.', ['code' => $warehouse->code]),
            ]);
        }

        return $warehouse;
    }
}
