<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecordVerificationManualRecord extends Model
{
    protected $fillable = [
        'barangay_id','resident_id','record_source','official_reference_number','record_date','resident_role',
        'record_disposition','factual_remarks','evidence_reference','verification_status','entry_type',
        'encoded_by','updated_by','archived_at','archived_by',
    ];

    protected function casts(): array
    {
        return ['record_date' => 'date', 'archived_at' => 'datetime'];
    }

    public function barangay(): BelongsTo { return $this->belongsTo(Barangay::class); }
    public function resident(): BelongsTo { return $this->belongsTo(Resident::class); }
    public function encoder(): BelongsTo { return $this->belongsTo(User::class, 'encoded_by'); }
    public function updater(): BelongsTo { return $this->belongsTo(User::class, 'updated_by'); }
    public function decisions(): HasMany { return $this->hasMany(RecordVerificationDecision::class, 'source_id')->where('source_type', 'manual_record'); }
}
