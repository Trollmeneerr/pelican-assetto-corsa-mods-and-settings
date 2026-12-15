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

    /*
     * Content Manager download links ("Download links" page). The plugin reads your AC content from an
     * S3-compatible bucket (RustFS, MinIO, AWS, Cloudflare R2, ...) exactly as it is: loose folders such as
     * content/cars/<car>/... Nothing is zipped or stored: when a player downloads a car, skin, track or weather,
     * the panel streams it to them as a zip straight from the bucket, and cfg/cm_content/content.json points there.
     * Admins enter the endpoint, bucket and key on the plugin's settings page; the rest is detected and saved here.
     */
    's3' => [
        // Address of the storage, e.g. https://s3.example.com. Empty = AWS S3.
        'endpoint' => env('ACM_S3_ENDPOINT', ''),
        // The same storage on the local network, e.g. http://192.168.1.10:9000, and whether the panel uses it.
        'lan_endpoint' => env('ACM_S3_LAN_ENDPOINT', ''),
        'use_lan' => (bool) env('ACM_S3_USE_LAN', false),
        // This panel on the local network, e.g. http://192.168.1.10:8080. Used for items switched to a LAN download link.
        'lan_panel_url' => env('ACM_LAN_PANEL_URL', ''),
        'bucket' => env('ACM_S3_BUCKET', ''),
        // Access key and secret (a RustFS / MinIO username and password also work). Only needs to read the bucket.
        'key' => env('ACM_S3_KEY', ''),
        'secret' => env('ACM_S3_SECRET', ''),
        // Detected when the settings are saved.
        'region' => env('ACM_S3_REGION', 'us-east-1'),
        'path_style' => (bool) env('ACM_S3_PATH_STYLE', true),
        // Folder in the bucket that holds cars/, tracks/ and weather/. Empty = detect.
        'prefix' => env('ACM_S3_PREFIX', ''),
    ],
];
