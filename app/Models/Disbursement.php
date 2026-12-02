<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property Carbon $disbursement_date
 * @property string $allocation_id
 * @property int|null $beneficiary_resident_id
 * @property string|null $supplier_id
 * @property string|null $assistance_type
 * @property string|null $beneficiary_sector
 * @property string|null $payee_type
 * @property bool $is_financial_assistance
 * @property string $payee
 * @property string $purpose
 * @property string $amount
 * @property string|null $dv_number
 * @property string|null $supporting_reference
 * @property string|null $status
 * @property int|null $prepared_by
 * @property int|null $approved_by
 * @property int|null $released_by
 * @property string|null $void_reason
 * @property-read Allocation $allocation
 * @property-read Resident|null $beneficiaryResident
 * @property-read Supplier|null $supplier
 * @property-read User|null $preparedBy
 * @property-read User|null $approvedBy
 * @property-read User|null $releasedBy
 */
class Disbursement extends Model
{
    use HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'disbursement_date',
        'allocation_id',
        'beneficiary_resident_id',
        'supplier_id',
        'assistance_type',
        'beneficiary_sector',
        'payee_type',
        'is_financial_assistance',
        'payee',
        'purpose',
        'amount',
        'dv_number',
        'supporting_reference',
        'status',
        'prepared_by',
        'approved_by',
        'released_by',
        'void_reason',
        'reversed_at',
        'reversed_by',
        'reversal_reason',
    ];

    protected function casts(): array
    {
        return [
            'disbursement_date' => 'date',
            'amount' => 'decimal:2',
            'reversed_at' => 'datetime',
            'is_financial_assistance' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Allocation, $this>
     */
    public function allocation(): BelongsTo
    {
        return $this->belongsTo(Allocation::class);
    }

    public function beneficiaryResident(): BelongsTo
    {
        return $this->belongsTo(Resident::class, 'beneficiary_resident_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }

    public function reversals(): HasMany
    {
        return $this->hasMany(DisbursementReversal::class);
    }
}
