<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Family extends Model
{
    protected $fillable = [
        'barangay_id',
        'household_id',
        'family_code',
        'family_name',
        'head_resident_id',
        'archived_at',
        'archived_by',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'archived_at' => 'datetime',
        ];
    }

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function head(): BelongsTo
    {
        return $this->belongsTo(Resident::class, 'head_resident_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(Resident::class, 'family_id');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(FamilyMembership::class);
    }

    public function householdHistory(): HasMany
    {
        return $this->hasMany(FamilyHouseholdHistory::class);
    }

    public function scopeActive($query): void
    {
        $query->whereNull('archived_at');
    }

    public function scopeArchived($query): void
    {
        $query->whereNotNull('archived_at');
    }
}
