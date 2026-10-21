<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Upload disk
    |--------------------------------------------------------------------------
    | Images are written to the "public" disk and exposed through the
    | storage symlink (`php artisan storage:link`).
    */
    'disk' => env('UPLOADS_DISK', 'public'),

    /*
    |--------------------------------------------------------------------------
    | Image limits
    |--------------------------------------------------------------------------
    | Shared by every image endpoint (assets today, repair media later).
    | SVG is intentionally excluded because it can carry scripts.
    */
    'images' => [
        'max_kb' => 10240,
        'mimes' => ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage folders
    |--------------------------------------------------------------------------
    */
    'paths' => [
        'assets' => 'assets',
        'repair_logs' => 'repair-logs',
    ],

];
