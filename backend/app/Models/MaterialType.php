<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MaterialType extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'tenant_id',
    ];

    /**
     * By its code or name, however it is written. The default type is
     * semi_finished, but the code can be changed, and imports add types of their
     * own, such as SEMI-FINISHED.
     */
    public function isSemiFinished(): bool
    {
        return collect([$this->code, $this->name])->contains(
            fn (?string $text) => str_starts_with(preg_replace('/[^a-z]/', '', mb_strtolower((string) $text)), 'semifinished'),
        );
    }

    public function materials(): HasMany
    {
        return $this->hasMany(Material::class);
    }
}
