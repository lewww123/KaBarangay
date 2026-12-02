<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResidentIncomeProfile extends Model
{
    protected $fillable = [
        'barangay_id',
        'resident_id',
        'sources',
        'amount',
        'bracket',
        'frequency',
        'reporting_period',
        'status',
        'other_text',
        'is_shared_income',
        'shared_income_owner_resident_id',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'barangay_id' => 'integer',
            'resident_id' => 'integer',
            'sources' => 'array',
            'amount' => 'decimal:2',
            'is_shared_income' => 'boolean',
            'shared_income_owner_resident_id' => 'integer',
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }

    /** @return BelongsTo<Barangay, $this> */
    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    /** @return BelongsTo<Resident, $this> */
    public function resident(): BelongsTo
    {
        return $this->belongsTo(Resident::class);
    }

    /** @return BelongsTo<Resident, $this> */
    public function sharedIncomeOwner(): BelongsTo
    {
        return $this->belongsTo(Resident::class, 'shared_income_owner_resident_id');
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
