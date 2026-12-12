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
     * S3-compatible bucket (AWS, MinIO, RustFS, Cloudflare R2, ...), zips each car, skin, track and weather
     * the server uses, and writes cfg/cm_content/content.json so players can download what they are missing.
     * Admins can set all of this on the plugin's settings page; that writes these .env values.
     */
    's3' => [
        // URL the panel uses to reach the storage, e.g. http://minio:9000. Empty = AWS S3.
        'endpoint' => env('ACM_S3_ENDPOINT', ''),
        // Web address of the bucket that players download from, e.g. https://s3.example.com/my-bucket or a CDN in front of it.
        // Empty = players download through the panel (/ac-content/...).
        'public_url' => env('ACM_S3_PUBLIC_URL', ''),
        'bucket' => env('ACM_S3_BUCKET', ''),
        'region' => env('ACM_S3_REGION', 'us-east-1'),
        'key' => env('ACM_S3_KEY', ''),
        'secret' => env('ACM_S3_SECRET', ''),
        'path_style' => (bool) env('ACM_S3_PATH_STYLE', true),
        // Folder in the bucket that holds cars/, tracks/ and weather/. Empty = detect ("content/" or the bucket root).
        'prefix' => env('ACM_S3_PREFIX', ''),
        // Folder the built zips are stored in. Only this folder needs to be publicly readable.
        'packages_prefix' => env('ACM_S3_PACKAGES_PREFIX', 'cm-packages/'),
    ],
];
