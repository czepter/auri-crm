<?php

$s3 = [
    'driver' => 's3',
    'key' => env('AWS_ACCESS_KEY_ID'),
    'secret' => env('AWS_SECRET_ACCESS_KEY'),
    'region' => env('AWS_DEFAULT_REGION'),
    'bucket' => env('AWS_BUCKET'),
    'url' => env('AWS_URL'),
    'temporary_url' => env('AWS_TEMPORARY_URL'),
    'endpoint' => env('AWS_ENDPOINT'),
    'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),

    // G-02: the AWS SDK's own opt-in trailer checksum ("when
    // supported") reads the whole request body up front to hash it,
    // which requires a seekable stream — exactly what the quarantine
    // ingest's part upload (php://input) never is, by the story's own
    // "never buffer a chunk" requirement. "when_required" leaves it
    // off unless an operation truly needs one, which UploadPart does
    // not. Also sidesteps relying on trailer-checksum support holding
    // across every S3-compatible backend this disk has to run on
    // unmodified (#50's own "anything whose support varies... is
    // out").
    'request_checksum_calculation' => 'when_required',
    'throw' => false,
    'report' => false,
];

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
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        'media' => $s3,

        ...(blank(env('DOCUMENTS_BUCKET')) ? ['documents' => $s3] : [
            'documents-bucket' => [
                ...$s3,
                'bucket' => env('DOCUMENTS_BUCKET'),
                'endpoint' => env('DOCUMENTS_ENDPOINT'),
                'key' => env('DOCUMENTS_ACCESS_KEY_ID'),
                'secret' => env('DOCUMENTS_SECRET_ACCESS_KEY'),
                'url' => null,
                'temporary_url' => null,
            ],
            // ADR-0002: reads fall back to the old copies until storage:move-documents has run.
            'documents' => [
                'driver' => 'documents',
                'primary' => 'documents-bucket',
                'fallback' => 'media',
                'throw' => false,
                'report' => false,
            ],
        ]),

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

    // App\Media\Support\ImageVariant: images libvips and GD process at once
    // per container, each costing up to a few hundred MB.
    'image_variant_slots' => (int) env('IMAGE_VARIANT_SLOTS', 2),

];
