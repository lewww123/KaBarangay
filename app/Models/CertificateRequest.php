<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateRequest extends Model
{
    protected $fillable = [
        'barangay_id',
        'resident_id',
        'certificate_id',
        'reference',
        'client_request_id',
        'client_payload_hash',
        'purpose',
        'fee',
        'or_number',
        'amount_paid',
        'is_waived',
        'collection_id',
        'fee_assessment_state',
        'fee_assessed_at',
        'fee_assessed_by',
        'fee_exemption_basis',
        'cancelled_at',
        'cancelled_by_resident_id',
        'payment_confirmed_at',
        'payment_confirmed_by',
        'status',
        'business_name',
        'business_address',
        'additional_details',
        'admin_note',
        'submitted_at',
        'reviewed_at',
        'processing_at',
        'ready_for_claim_at',
        'released_at',
        'rejected_at',
    ];

    protected function casts(): array
    {
        return [
            'fee' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'is_waived' => 'boolean',
            'fee_assessed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'payment_confirmed_at' => 'datetime',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'processing_at' => 'datetime',
            'ready_for_claim_at' => 'datetime',
            'released_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    public function resident(): BelongsTo
    {
        return $this->belongsTo(Resident::class);
    }

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(Certificate::class)->withoutGlobalScope('approved_barangay_catalog');
    }

    /**
     * @return BelongsTo<Collection, $this>
     */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    public function feeAssessedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'fee_assessed_by');
    }

    public function paymentConfirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payment_confirmed_by');
    }

    public function cancelledByResident(): BelongsTo
    {
        return $this->belongsTo(Resident::class, 'cancelled_by_resident_id');
    }

    public function statusHistories()
    {
        return $this->hasMany(CertificateRequestStatusHistory::class)->orderBy('changed_at')->orderBy('id');
    }
}
