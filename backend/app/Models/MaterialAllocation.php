<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaterialAllocation extends Model
{
    use Auditable;
    use HasFactory;
    use HasTenant;

    const STATUS_ALLOCATED = 'allocated';

    const STATUS_CONSUMED = 'consumed';

    const STATUS_RETURNED = 'returned';

    protected $fillable = [
        'batch_id',
        'batch_step_id',
        'material_id',
        'work_order_id',
        // The location this allocation is consumed from, frozen on first deduction.
        'consumption_warehouse_id',
        'allocated_qty',
        'expected_qty',
        'returned_qty',
        // What calling off the order put back, to take again if it is reopened.
        'released_qty',
        'released_lots',
        'consumed_qty',
        'consumption_recorded',
        // How much of it has already been taken off that location's balance.
        'location_deducted_qty',
        'adjustment_qty',
        'scrap_qty',
        'status',
        'allocated_by',
        'allocated_at',
        'consumed_at',
        'unit_price_snapshot',
        'price_currency_snapshot',
        'tenant_id',
    ];

    protected function casts(): array
    {
        return [
            'allocated_qty' => 'decimal:4',
            'expected_qty' => 'decimal:4',
            'returned_qty' => 'decimal:4',
            'released_qty' => 'decimal:4',
            'released_lots' => 'array',
            'consumed_qty' => 'decimal:4',
            'consumption_recorded' => 'boolean',
            'location_deducted_qty' => 'decimal:4',
            'adjustment_qty' => 'decimal:4',
            'scrap_qty' => 'decimal:4',
            'allocated_at' => 'datetime',
            'consumed_at' => 'datetime',
            'unit_price_snapshot' => 'decimal:4',
        ];
    }

    /**
     * Material running batches hold. Cancelling or closing an order can leave
     * its allocations open; nothing runs there any more, so they hold nothing.
     *
     * @param  Builder<MaterialAllocation>  $query
     */
    public function scopeHeldByRunningBatches(Builder $query): void
    {
        $query->where('status', self::STATUS_ALLOCATED)
            ->whereHas('batch', fn (Builder $batch) => $batch
                ->whereNotIn('status', [Batch::STATUS_DONE, Batch::STATUS_CANCELLED])
                ->whereHas('workOrder', fn (Builder $order) => $order->whereNotIn('status', WorkOrder::TERMINAL_STATUSES)));
    }

    /**
     * What open orders have taken: material their running batches hold, and
     * material their finished and cancelled ones have used. Not what a reopened
     * order used before: the ERP already knows that.
     *
     * @param  Builder<MaterialAllocation>  $query
     */
    public function scopeTakenByOpenOrders(Builder $query): void
    {
        $query->whereHas('batch', fn (Builder $batch) => $batch
            ->whereHas('workOrder', fn (Builder $order) => $order->whereNotIn('status', WorkOrder::TERMINAL_STATUSES)))
            ->where(fn (Builder $taken) => $taken
                ->where('status', self::STATUS_CONSUMED)
                ->orWhere(fn (Builder $held) => $held->heldByRunningBatches()))
            ->whereNotIn('id', self::knownToErp()->select('id'));
    }

    /**
     * Used by the time the order was last finished, so in what the ERP was told
     * then. That stays so when the order is reopened. Orders finished before
     * every way of finishing one recorded the time may only have their release
     * document, when it lists the material. One made by hand counts only where
     * it marks the material as used on the shop floor, as automatic ones do
     * since that was added.
     *
     * @param  Builder<MaterialAllocation>  $query
     */
    public function scopeKnownToErp(Builder $query): void
    {
        $query->where('status', self::STATUS_CONSUMED)
            ->where(fn (Builder $known) => $known
                ->whereHas('batch.workOrder', fn (Builder $order) => $order
                    ->whereColumn('work_orders.completed_at', '>=', 'material_allocations.consumed_at'))
                ->orWhereExists(StockDocument::query()
                    ->where('type', StockDocument::TYPE_MATERIAL_ISSUE)
                    ->where('status', '!=', StockDocument::STATUS_CANCELLED)
                    ->whereColumn('stock_documents.work_order_id', 'material_allocations.work_order_id')
                    ->whereColumn('stock_documents.created_at', '>=', 'material_allocations.consumed_at')
                    ->whereHas('lines', fn (Builder $line) => $line
                        ->whereColumn('stock_document_lines.material_id', 'material_allocations.material_id')
                        ->where(fn (Builder $told) => $told
                            ->where('stock_document_lines.booked_at_source', true)
                            ->orWhereNull('stock_documents.created_by_id')))
                    ->toBase()));
    }

    /**
     * While the batch runs, all it was given, or what it has used if that is
     * more. Once it has finished or been cancelled, what it used and scrapped:
     * the rest went back.
     */
    public function takenQuantity(): float
    {
        $used = (float) $this->consumed_qty + (float) $this->scrap_qty;

        return match ($this->status) {
            self::STATUS_CONSUMED => $used,
            self::STATUS_ALLOCATED => max((float) $this->allocated_qty, $used),
            default => 0.0,
        };
    }

    /**
     * Difference between what was actually consumed and what was expected.
     * Positive = used more than BOM said. Useful for scrap analysis.
     */
    public function getVarianceQtyAttribute(): float
    {
        return (float) $this->consumed_qty - (float) $this->expected_qty;
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    /** The step that takes it; for material taken at the start, the batch's first step. */
    public function batchStep(): BelongsTo
    {
        return $this->belongsTo(BatchStep::class);
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function allocatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'allocated_by');
    }

    /** The location this allocation's consumption is booked against. */
    public function consumptionWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'consumption_warehouse_id');
    }

    /**
     * What it picked from each lot. A lot that moved between warehouses can have
     * a pick in each.
     *
     * @return \Illuminate\Support\Collection<int, array{lot_id: int, lot_number: ?string, picked_qty: float}>
     */
    public function pickedLots(): \Illuminate\Support\Collection
    {
        return $this->lotPicks->groupBy('material_lot_id')->values()->map(fn ($picks) => [
            'lot_id' => (int) $picks->first()->material_lot_id,
            'lot_number' => $picks->first()->lot?->lot_number,
            'picked_qty' => round((float) $picks->sum('picked_qty'), 4),
        ]);
    }

    public function lotPicks(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(AllocationLotPick::class, 'material_allocation_id');
    }
}
