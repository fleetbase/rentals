<?php

/**
 * -------------------------------------------
 * Fleetbase Vehicle Rentals Configuration
 * -------------------------------------------
 */
return [
    'api' => [
        'routing' => [
            'prefix'          => 'rentals',
            'internal_prefix' => 'int',
            'version_prefix'  => 'v1',
        ],
    ],
    'documents' => [
        // The disk licence and identity scans are kept on. Empty: the default disk. Keep it private.
        'disk' => env('RENTALS_DOCUMENTS_DISK'),
    ],
];
