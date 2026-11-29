<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PackagingType extends Model
{
    use Auditable, BelongsToTenant;

    protected $attributes = ['is_active' => true];

    protected $fillable = ['name', 'code', 'unit_value', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'unit_value' => 'integer'];
    }

    public function levels(): HasMany
    {
        return $this->hasMany(PackagingLevel::class);
    }
}
