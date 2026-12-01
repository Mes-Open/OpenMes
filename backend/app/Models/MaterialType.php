<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MaterialType extends Model
{
    use HasFactory;

    /** Code of the type MaterialTypesSeeder adds for semi-finished products. */
    public const SEMI_FINISHED = 'semi_finished';

    protected $fillable = [
        'code',
        'name',
        'tenant_id',
    ];

    /** However the code is written: imports and other seeders add their own, such as SEMI-FINISHED. */
    public function isSemiFinished(): bool
    {
        return str_replace(['-', ' '], '_', mb_strtolower(trim((string) $this->code))) === self::SEMI_FINISHED;
    }

    public function materials(): HasMany
    {
        return $this->hasMany(Material::class);
    }
}
