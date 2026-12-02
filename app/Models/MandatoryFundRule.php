<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class MandatoryFundRule extends Model
{
    use HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'code',
        'label',
        'percentage',
        'basis',
        'legal_basis',
        'official_reference_url',
        'attribution_allowed',
        'restrictions',
        'effective_from_year',
        'effective_to_year',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'percentage' => 'decimal:3',
            'attribution_allowed' => 'boolean',
            'restrictions' => 'array',
            'effective_from_year' => 'integer',
            'effective_to_year' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
