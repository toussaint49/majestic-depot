<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Casiers vides comptés pour un format (type de casier + type de bouteille). */
class InventoryPackagingLine extends Model
{
    use BelongsToTenant;

    protected $fillable = ['crate_type_id', 'bottle_type_id', 'bottles_per_crate', 'empty_crates', 'missing_bottles'];

    protected function casts(): array
    {
        return ['bottles_per_crate' => 'integer', 'empty_crates' => 'integer', 'missing_bottles' => 'integer'];
    }

    public function inventory(): BelongsTo
    {
        return $this->belongsTo(Inventory::class);
    }

    public function crateType(): BelongsTo
    {
        return $this->belongsTo(PackagingType::class, 'crate_type_id');
    }

    public function bottleType(): BelongsTo
    {
        return $this->belongsTo(PackagingType::class, 'bottle_type_id');
    }
}
