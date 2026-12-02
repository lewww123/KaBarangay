<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AnnualBudgetFundingSource extends Model
{
    use HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'annual_budget_id',
        'fund_source_id',
        'original_amount',
    ];

    protected function casts(): array
    {
        return [
            'original_amount' => 'decimal:2',
        ];
    }

    public function annualBudget(): BelongsTo
    {
        return $this->belongsTo(AnnualBudget::class);
    }

    public function fundSource(): BelongsTo
    {
        return $this->belongsTo(FinancialFundSource::class, 'fund_source_id');
    }
}
