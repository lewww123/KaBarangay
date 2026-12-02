<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecordVerificationDecisionHistory extends Model
{
    protected $fillable = [
        'decision_id','barangay_id','resident_id','source_type','source_id',
        'previous_outcome','new_outcome','remarks','actor_id','action','changed_at',
    ];

    protected function casts(): array
    {
        return ['changed_at' => 'datetime'];
    }

    public function decision(): BelongsTo { return $this->belongsTo(RecordVerificationDecision::class, 'decision_id'); }
    public function actor(): BelongsTo { return $this->belongsTo(User::class, 'actor_id'); }
}
