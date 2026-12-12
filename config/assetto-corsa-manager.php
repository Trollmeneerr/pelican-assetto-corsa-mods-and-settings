<?php

return [
    /*
     * Largest upload (archive or folder) the content installer accepts, in GB, measured unpacked.
     * The panel host needs roughly 2.5x this much free disk while an install runs.
     */
    'max_upload_gb' => (int) env('ACM_MAX_UPLOAD_GB', 40),

    /* Memory for the background unpack / install worker. */
    'worker_memory' => env('ACM_WORKER_MEMORY', '1G'),

    /* Abandoned uploads and finished jobs older than this are removed (hours). */
    'stale_hours' => (int) env('ACM_STALE_HOURS', 24),

    /*
     * Which servers get the Assetto Corsa pages. A server matches when its egg id is listed, or its
     * startup command or egg name contains one of the words below (case-insensitive) and its egg name
     * contains none of the "exclude" words. Each value can also be set as a comma-separated list in .env.
     */
    'detect' => [
        'egg_ids' => env('ACM_EGG_IDS', ''),
        'startup_contains' => env('ACM_STARTUP_CONTAINS', 'assettoserver'),
        'egg_name_contains' => env('ACM_EGG_NAME_CONTAINS', 'assetto corsa'),
        'exclude' => env('ACM_EGG_NAME_EXCLUDE', 'competizione'),
    ],
];
