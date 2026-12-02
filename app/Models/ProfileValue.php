<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProfileValue extends Model
{
    protected $fillable = [
        'barangay_id',
        'owner_type',
        'owner_id',
        'resident_id',
        'family_id',
        'household_id',
        'field_definition_id',
        'state',
        'value_text',
        'value_number',
        'value_date',
        'value_boolean',
        'value_option',
        'value_options',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'resident_id' => 'integer',
            'family_id' => 'integer',
            'household_id' => 'integer',
            'value_number' => 'decimal:6',
            'value_date' => 'date',
            'value_boolean' => 'boolean',
            'value_options' => 'array',
        ];
    }

    /** @return BelongsTo<ProfilingFieldDefinition, $this> */
    public function definition(): BelongsTo
    {
        return $this->belongsTo(ProfilingFieldDefinition::class, 'field_definition_id');
    }

    /** @return BelongsTo<Resident, $this> */
    public function resident(): BelongsTo
    {
        return $this->belongsTo(Resident::class, 'resident_id');
    }

    /** @return BelongsTo<Family, $this> */
    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class, 'family_id');
    }

    /** @return BelongsTo<Household, $this> */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class, 'household_id');
    }

    /** @return BelongsTo<Barangay, $this> */
    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
