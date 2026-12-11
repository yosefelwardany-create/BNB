<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        /*
         * Booking websites' own images: logos and hero photos.
         *
         * Local for now, served through the site's own media route. Render
         * wipes local storage on every deploy, which is why a site's
         * readiness check refuses this disk; Cloudflare R2 replaces it.
         */
        // A booking website's own images: logos and home-page photos. On the
        // server's disk they do not survive a deploy, so production keeps
        // them in Cloudflare R2 (MEDIA_DISK=r2), linked from R2_PUBLIC_URL.
        'media' => env('MEDIA_DISK', 'local') === 'r2' ? [
            'driver' => 's3',
            'key' => env('R2_ACCESS_KEY_ID'),
            'secret' => env('R2_SECRET_ACCESS_KEY'),
            'region' => 'auto',
            'bucket' => env('R2_BUCKET'),
            'endpoint' => env('R2_ENDPOINT'),
            'url' => env('R2_PUBLIC_URL'),
            'use_path_style_endpoint' => true,
            'throw' => false,
            'report' => false,
        ] : [
            'driver' => 'local',
            'root' => storage_path('app/media'),
            'throw' => false,
            'report' => false,
        ],

        /*
         * Photos and files on guest messages: a guest's passport, a payment
         * screenshot, the house manual a person attaches to a reply.
         *
         * Never the `media` disk above, whose R2 bucket is public by link.
         * This one is private and has no `url`: a file is read back only
         * through the inbox's endpoint, after it checks the organisation,
         * `messages.view` and the person's properties. ATTACHMENTS_DISK=r2
         * (or s3) with a private ATTACHMENTS_BUCKET keeps them across deploys;
         * the R2 key, secret and endpoint are reused unless their own are set.
         * Local otherwise, which a deploy wipes, and the composer says so.
         */
        'attachments' => in_array(env('ATTACHMENTS_DISK', 'local'), ['r2', 's3'], true) ? [
            'driver' => 's3',
            'key' => env('ATTACHMENTS_ACCESS_KEY_ID') ?: env('R2_ACCESS_KEY_ID'),
            'secret' => env('ATTACHMENTS_SECRET_ACCESS_KEY') ?: env('R2_SECRET_ACCESS_KEY'),
            'region' => env('ATTACHMENTS_REGION') ?: 'auto',
            'bucket' => env('ATTACHMENTS_BUCKET'),
            'endpoint' => env('ATTACHMENTS_ENDPOINT') ?: env('R2_ENDPOINT'),
            'use_path_style_endpoint' => true,
            'visibility' => 'private',
            'throw' => false,
            'report' => false,
        ] : [
            'driver' => 'local',
            'root' => storage_path('app/private/message-attachments'),
            'visibility' => 'private',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
