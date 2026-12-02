<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProfilingFieldDefinition extends Model
{
    protected $fillable = [
        'category_id',
        'field_key',
        'label',
        'description',
        'owner_type',
        'data_type',
        'options',
        'display_order',
        'is_required',
        'is_active',
        'is_sensitive',
        'collection_enabled',
        'source_type',
        'source_column',
        'availability_status',
        'clarification_required',
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'display_order' => 'integer',
            'is_required' => 'boolean',
            'is_active' => 'boolean',
            'is_sensitive' => 'boolean',
            'collection_enabled' => 'boolean',
        ];
    }

    /** @return BelongsTo<ProfilingCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProfilingCategory::class, 'category_id');
    }

    /** @return HasMany<ProfileValue, $this> */
    public function values(): HasMany
    {
        return $this->hasMany(ProfileValue::class, 'field_definition_id');
    }
}
