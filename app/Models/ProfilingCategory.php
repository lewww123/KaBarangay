<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProfilingCategory extends Model
{
    protected $fillable = [
        'category_key',
        'label',
        'description',
        'display_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'display_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<ProfilingFieldDefinition, $this> */
    public function fields(): HasMany
    {
        return $this->hasMany(ProfilingFieldDefinition::class, 'category_id');
    }
}
