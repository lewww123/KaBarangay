<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Age Group Classifications
    |--------------------------------------------------------------------------
    |
    | Local working age-group classifications for Population Analytics and
    | related community profiling reports. These are configurable for
    | consistent encoding and reporting; they are not claimed as official CHIS
    | classifications unless separately validated.
    |
    | Each group defines an inclusive min/max age in whole years at report time.
    | Use null for an open upper bound.
    |
    */
    'age_groups' => [
        ['key' => '0_4', 'label' => '0-4', 'min' => 0, 'max' => 4],
        ['key' => '5_9', 'label' => '5-9', 'min' => 5, 'max' => 9],
        ['key' => '10_14', 'label' => '10-14', 'min' => 10, 'max' => 14],
        ['key' => '15_19', 'label' => '15-19', 'min' => 15, 'max' => 19],
        ['key' => '20_24', 'label' => '20-24', 'min' => 20, 'max' => 24],
        ['key' => '25_34', 'label' => '25-34', 'min' => 25, 'max' => 34],
        ['key' => '35_44', 'label' => '35-44', 'min' => 35, 'max' => 44],
        ['key' => '45_54', 'label' => '45-54', 'min' => 45, 'max' => 54],
        ['key' => '55_64', 'label' => '55-64', 'min' => 55, 'max' => 64],
        ['key' => '65_plus', 'label' => '65+', 'min' => 65, 'max' => null],
    ],

    'age_group_note' => 'Local working age-group classifications for consistent reporting; not verified official CHIS classifications.',

    'snapshot' => [
        'schedule_enabled' => env('POPULATION_SNAPSHOT_SCHEDULE_ENABLED', false),
        'timezone' => 'Asia/Manila',
        'run_time' => '23:59',
        'source_version' => 1,
    ],
];
