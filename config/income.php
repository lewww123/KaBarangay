<?php

$csv = static function (string $key): array {
    $value = env($key, '');

    if (! is_string($value) || trim($value) === '') {
        return [];
    }

    return array_values(array_filter(
        array_map(static fn (string $item): string => trim($item), explode(',', $value)),
        static fn (string $item): bool => $item !== '',
    ));
};

return [
    'collection_enabled' => filter_var(env('KABARANGAY_INCOME_COLLECTION_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'permissions' => [
        'view' => [
            'departments' => $csv('KABARANGAY_INCOME_VIEW_DEPARTMENTS'),
            'positions' => $csv('KABARANGAY_INCOME_VIEW_POSITIONS'),
        ],
        'edit' => [
            'departments' => $csv('KABARANGAY_INCOME_EDIT_DEPARTMENTS'),
            'positions' => $csv('KABARANGAY_INCOME_EDIT_POSITIONS'),
        ],
        'aggregate' => [
            'departments' => $csv('KABARANGAY_INCOME_AGGREGATE_DEPARTMENTS'),
            'positions' => $csv('KABARANGAY_INCOME_AGGREGATE_POSITIONS'),
        ],
    ],

    'sources' => [
        'Employment',
        'Business',
        'Farming',
        'Fishing',
        'Remittance',
        'Pension',
        'Rental',
        'Other',
    ],

    'other_source' => 'Other',

    'frequencies' => [
        'daily',
        'weekly',
        'monthly',
        'annual',
        'seasonal',
        'irregular',
    ],

    'frequency_labels' => [
        'daily' => 'Daily',
        'weekly' => 'Weekly',
        'monthly' => 'Monthly',
        'annual' => 'Annual',
        'seasonal' => 'Seasonal',
        'irregular' => 'Irregular',
    ],

    'statuses' => [
        'Recorded',
        'No Income',
        'Unknown',
        'Not Recorded',
        'Not Applicable',
        'Prefer Not to Answer',
    ],

    'status_labels' => [
        'Recorded' => 'Recorded',
        'No Income' => 'No Income',
        'Unknown' => 'Unknown',
        'Not Recorded' => 'Not Recorded',
        'Not Applicable' => 'Not Applicable',
        'Prefer Not to Answer' => 'Prefer Not to Answer',
    ],

    'status_recorded' => 'Recorded',
    'status_not_recorded' => 'Not Recorded',

    'normalization' => [
        'factors' => [
            'daily' => null,
            'weekly' => null,
            'monthly' => '1',
            'annual' => '1/12',
            'seasonal' => null,
            'irregular' => null,
        ],
        'notes' => [
            'daily' => 'No normalization factor is configured locally; excluded from normalized monthly totals.',
            'weekly' => 'No normalization factor is configured locally; excluded from normalized monthly totals.',
            'monthly' => 'One month of income is one month.',
            'annual' => 'Annual income is divided by twelve to produce a monthly equivalent.',
            'seasonal' => 'Seasonal income has no locally configured monthly equivalent; excluded from normalized monthly totals.',
            'irregular' => 'Irregular income has no locally configured monthly equivalent; excluded from normalized monthly totals.',
        ],
        'policy' => 'Only frequencies with an explicit rational factor contribute to normalized monthly totals. Null factors are counted as unnormalizable, never as zero.',
    ],

    'bracket_to_amount' => [
        'enabled' => filter_var(env('KABARANGAY_INCOME_BRACKET_TO_AMOUNT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'amounts' => [],
        'note' => 'Bracket-to-amount conversion is disabled by default. Brackets are categorical and never become exact amounts.',
    ],
];
