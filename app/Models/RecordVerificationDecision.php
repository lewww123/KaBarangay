<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecordVerificationDecision extends Model
{
    protected $fillable = [
        'barangay_id','resident_id','source_type','source_id','verification_outcome','remarks',
        'reviewed_by','reviewed_at','approved_by','approved_at','is_current','source_synced_at','is_stale','sync_error',
    ];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'approved_at' => 'datetime', 'is_current' => 'boolean', 'source_synced_at' => 'datetime', 'is_stale' => 'boolean'];
    }

    public function barangay(): BelongsTo { return $this->belongsTo(Barangay::class); }
    public function resident(): BelongsTo { return $this->belongsTo(Resident::class); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
    public function approver(): BelongsTo { return $this->belongsTo(User::class, 'approved_by'); }
    public function histories(): HasMany { return $this->hasMany(RecordVerificationDecisionHistory::class, 'decision_id'); }
}
