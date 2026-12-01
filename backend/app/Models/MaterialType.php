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

    public function materials(): HasMany
    {
        return $this->hasMany(Material::class);
    }
}
