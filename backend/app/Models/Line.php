<?php

namespace App\Models;

use App\Models\Concerns\HasCustomFields;
use App\Models\Concerns\HasModuleRelations;
use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class Line extends Model
{
    use HasCustomFields, HasFactory, HasModuleRelations, HasTenant;
    use SoftDeletesWithAudit;

    protected $fillable = [
        'area_id',
        'division_id',
        // Stock location this line consumes from; null when stock is not tracked per location.
        'warehouse_id',
        'code',
        'name',
        'description',
        'is_active',
        'tenant_id',
        'view_template_id',
        'default_operator_view',
        'planning_efficiency_pct',
        'max_parallel_orders',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'planning_efficiency_pct' => 'float',
            'max_parallel_orders' => 'integer',
        ];
    }

    /**
     * The share of calendar capacity planning may load, as a 0–1 factor.
     *
     * A missing or out-of-range value reads as 100 % rather than as zero
     * capacity: an unset factor must leave the line's capacity untouched.
     */
    public function planningEfficiencyFactor(): float
    {
        $pct = (float) ($this->planning_efficiency_pct ?? 100);

        return $pct > 0 && $pct <= 100 ? $pct / 100 : 1.0;
    }

    /**
     * How many work orders the planner lets this line run at the same time
     * before it calls an overlap a conflict. Never less than one.
     */
    public function parallelOrderCapacity(): int
    {
        return max(1, (int) ($this->max_parallel_orders ?? 1));
    }

    /** The stock location this line's consumption comes off. */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * Get the workstations for this line.
     */
    public function workstations(): HasMany
    {
        return $this->hasMany(Workstation::class);
    }

    /**
     * Get the work orders for this line.
     */
    public function workOrders(): HasMany
    {
        return $this->hasMany(WorkOrder::class);
    }

    /**
     * Get the users assigned to this line.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'line_user')->using(LineUser::class);
    }

    /**
     * Get the custom statuses defined for this line.
     */
    public function lineStatuses(): HasMany
    {
        return $this->hasMany(LineStatus::class);
    }

    /**
     * Get the view template assigned to this line.
     */
    public function viewTemplate(): BelongsTo
    {
        return $this->belongsTo(ViewTemplate::class);
    }

    /**
     * Get the view columns configured for this line's workstation view.
     */
    public function viewColumns(): HasMany
    {
        return $this->hasMany(LineViewColumn::class)->orderBy('sort_order');
    }

    /**
     * Get effective view columns: from template first, fallback to line-specific.
     */
    public function getEffectiveViewColumns(): \Illuminate\Support\Collection
    {
        if ($this->viewTemplate) {
            return collect($this->viewTemplate->columns ?? []);
        }

        return $this->viewColumns->map(fn ($c) => ['label' => $c->label, 'key' => $c->key, 'source' => $c->source]);
    }

    /**
     * Get product types assigned to this line.
     */
    public function productTypes(): BelongsToMany
    {
        return $this->belongsToMany(ProductType::class, 'line_product_type');
    }

    /**
     * Returns active workstations for this line.
     * If none are configured, returns a virtual stand-in representing the line itself.
     */
    public function effectiveWorkstations(): Collection
    {
        $ws = $this->workstations()->where('is_active', true)->get();

        if ($ws->isEmpty()) {
            return collect([(object) [
                'id' => null,
                'name' => $this->name,
                'code' => $this->code,
                'is_active' => true,
                'is_line_itself' => true,
            ]]);
        }

        return $ws->map(function ($w) {
            $w->is_line_itself = false;

            return $w;
        });
    }

    /**
     * Scope to get only active lines.
     */
    /**
     * Active lines the user may pick on the operator line picker: an operator's
     * assigned lines, every active line for an admin. An admin is rarely
     * assigned to a line, and without this the operator screens (and the
     * admin's operator view) ended on "No lines assigned". The operator screens
     * already accept any line from an admin (OperatorWorkstationSelection).
     */
    public static function selectableBy(User $user): \Illuminate\Database\Eloquent\Builder
    {
        $query = static::query()->where('is_active', true);

        return $user->hasRole('Admin')
            ? $query->orderBy('name')
            : $query->whereIn('lines.id', $user->lines()->select('lines.id'));
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /** Children soft-deleted/restored together with this model (mirrors DB FK cascades). */
    public function softDeleteCascades(): array
    {
        return [
            [\App\Models\Workstation::class, 'line_id'],
            [\App\Models\LineViewColumn::class, 'line_id'],
        ];
    }
}
