<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PopulationSnapshot extends Model
{
    protected $fillable = [
        'barangay_id',
        'as_of',
        'captured_at',
        'purok_id',
        'sex',
        'age_group',
        'sector',
        'resident_count',
        'senior_count',
        'pwd_count',
        'regular_count',
        'household_count',
        'family_count',
        'source_version',
    ];

    protected function casts(): array
    {
        return [
            'as_of' => 'date',
            'captured_at' => 'datetime',
            'purok_id' => 'integer',
            'resident_count' => 'integer',
            'senior_count' => 'integer',
            'pwd_count' => 'integer',
            'regular_count' => 'integer',
            'household_count' => 'integer',
            'family_count' => 'integer',
        ];
    }

    /** @return BelongsTo<Barangay, $this> */
    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }
}
