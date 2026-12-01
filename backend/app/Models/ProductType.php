<?php

namespace App\Models;

use App\Models\Concerns\HasCustomFields;
use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

class ProductType extends Model
{
    use HasCustomFields, HasFactory, HasTenant;
    use SoftDeletesWithAudit;

    /**
     * `image_path` / `image_mime` are deliberately NOT fillable — they are
     * written only by the controller after ImageSanitizer has re-encoded the
     * upload, never from request input.
     */
    protected $fillable = [
        'code',
        'name',
        'description',
        // ERP classification + source identity (#212), filled by an ERP import.
        'category',
        'external_code',
        'external_system',
        'unit_of_measure',
        'is_active',
        'tenant_id',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * Units of measure that count whole pieces. A product measured in one of
     * these (or with no unit at all — the default is pcs) cannot be logged,
     * scrapped or batched in fractions; kg, m, l and the like can.
     */
    public const COUNTED_UNITS = ['pcs', 'pc', 'piece', 'pieces', 'ea', 'each', 'unit', 'units', 'szt', 'szt.', 'sztuka', 'sztuk'];

    public function isCountedInPieces(): bool
    {
        $unit = mb_strtolower(trim((string) $this->unit_of_measure));

        return $unit === '' || in_array($unit, self::COUNTED_UNITS, true);
    }

    protected static function booted(): void
    {
        // Only drop the photo on a permanent delete — a soft delete is
        // reversible, and a restore from Trash should come back whole.
        static::forceDeleted(function (self $productType) {
            if ($productType->image_path) {
                Storage::delete($productType->image_path);
            }
        });
    }

    /**
     * Get the process templates for this product type.
     */
    public function processTemplates(): HasMany
    {
        return $this->hasMany(ProcessTemplate::class);
    }

    /**
     * Get the active process template for this product type.
     */
    public function activeProcessTemplate()
    {
        return $this->hasMany(ProcessTemplate::class)
            ->where('is_active', true)
            ->orderBy('version', 'desc')
            ->first();
    }

    /**
     * Get the work orders for this product type.
     */
    public function workOrders(): HasMany
    {
        return $this->hasMany(WorkOrder::class);
    }

    /**
     * Get the lines this product type is assigned to.
     */
    public function lines(): BelongsToMany
    {
        return $this->belongsToMany(Line::class, 'line_product_type');
    }

    /**
     * Scope to get only active product types.
     */
    /**
     * Get the LOT sequence for this product type.
     */
    public function lotSequence(): HasOne
    {
        return $this->hasOne(LotSequence::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /** Per-warehouse finished-goods balances for this product (#212). */
    public function warehouseStocks(): HasMany
    {
        return $this->hasMany(WarehouseStock::class);
    }

    /**
     * What makes this product a semi-finished part, or null when it isn't one.
     * It is one when another product is made with it, as itself or as a material
     * its processes produce, or when such a material is a semi-finished one. A
     * produced material alone doesn't make it one: a product for sale can have
     * one too, to trace its lots.
     *
     * @return array{materials: list<array{code: string, name: string}>, used_in: list<array{code: string|null, name: string}>}|null
     */
    public function semiFinishedUse(): ?array
    {
        $materials = Material::producedByProduct($this->id)->with('materialType:id,code')->orderBy('code')->get();
        $usedIn = static::active()
            ->whereKeyNot($this->id)
            ->whereHas('processTemplates', fn ($template) => $template
                ->where('is_active', true)
                ->whereHas('bomItems', fn ($item) => $item->where(fn ($part) => $part
                    ->where('product_type_id', $this->id)
                    ->orWhereIn('material_id', $materials->modelKeys()))))
            ->orderBy('name')
            ->orderBy('code')
            ->get();

        if ($usedIn->isEmpty() && ! $materials->contains(fn (Material $material) => $material->materialType?->code === MaterialType::SEMI_FINISHED)) {
            return null;
        }

        return [
            'materials' => $materials->map->only('code', 'name')->all(),
            'used_in' => $usedIn->map->only('code', 'name')->all(),
        ];
    }

    /**
     * Authenticated stream URL for the product photo, or null when there is
     * none. The stored file is never web-reachable directly.
     *
     * The URL is `/{id}/image` whatever the photo is, so it carries the head
     * of the file's random name as a cache buster: a replacement busts the
     * browser's private hour-long copy, while renaming the product — or any
     * other edit to the row — leaves the cached image alone.
     */
    public function imageUrl(): ?string
    {
        if (! $this->image_path) {
            return null;
        }

        return route('admin.product-types.image', $this)
            .'?v='.substr(pathinfo($this->image_path, PATHINFO_FILENAME), 0, 8);
    }
}
