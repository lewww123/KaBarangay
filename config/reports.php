<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Community Profiling Report Signatories
    |--------------------------------------------------------------------------
    |
    | Configurable authorized signatories for profiling reports. Leave names
    | blank when no authorized signatory is assigned; templates must not invent
    | names. Positions may be customized per barangay deployment.
    |
    */
    'signatories' => [
        [
            'role' => 'Prepared by',
            'name' => env('KABARANGAY_REPORT_PREPARED_BY', ''),
            'position' => env('KABARANGAY_REPORT_PREPARED_BY_POSITION', 'Authorized Staff'),
        ],
        [
            'role' => 'Certified correct by',
            'name' => env('KABARANGAY_REPORT_CERTIFIED_BY', ''),
            'position' => env('KABARANGAY_REPORT_CERTIFIED_BY_POSITION', 'Punong Barangay / Authorized Signatory'),
        ],
    ],
];
