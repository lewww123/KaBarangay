<?php

return [
    'enabled' => filter_var(env('RECORD_VERIFICATION_ENABLED', false), FILTER_VALIDATE_BOOL),
    'certificate_type_enabled' => filter_var(env('RECORD_VERIFICATION_CERTIFICATE_ENABLED', false), FILTER_VALIDATE_BOOL),
    'final_approval_enabled' => filter_var(env('RECORD_VERIFICATION_FINAL_APPROVAL_ENABLED', false), FILTER_VALIDATE_BOOL),
    'production_enforcement_enabled' => filter_var(env('RECORD_VERIFICATION_PRODUCTION_ENFORCEMENT_ENABLED', false), FILTER_VALIDATE_BOOL),

    'official_received_lupon_statuses' => [
        'Submitted', 'Under Review', 'For Payment', 'Payment Verification', 'Payment Verified', 'Accepted', 'Rejected',
    ],
    'excluded_lupon_statuses' => ['Draft'],

    'permissions' => [
        'view' => ['departments' => ['clerk', 'admin'], 'positions' => []],
        'encode' => ['departments' => ['clerk'], 'positions' => []],
        'correct' => ['departments' => ['clerk'], 'positions' => []],
        'review' => ['departments' => ['clerk', 'admin'], 'positions' => []],
        'approve' => ['departments' => ['admin'], 'positions' => []],
        'preview_report' => ['departments' => ['clerk', 'admin'], 'positions' => []],
        'export_report' => ['departments' => ['clerk', 'admin'], 'positions' => []],
    ],

    'reports' => [
        'signatories' => [
            ['role' => 'Prepared by', 'name' => '', 'position' => 'Authorized Clerk/Staff'],
            ['role' => 'Reviewed by', 'name' => '', 'position' => 'Authorized Reviewer'],
            ['role' => 'Certified correct by', 'name' => '', 'position' => 'Punong Barangay / Authorized Signatory'],
        ],
    ],

    'certificate' => [
        'name' => 'Certificate of No Derogatory Record',
        'code' => 'NO_DEROGATORY',
        'fee' => null,
        'description' => 'Confirms that, based on authorized official barangay record verification, no verified derogatory finding is recorded for the applicant, subject to approved policy and physical record checks.',
        'validity_days' => null,
        'grounds_for_non_issuance' => [],
    ],
];
