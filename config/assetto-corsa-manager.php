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
    'stale_hours' => 24,
];
