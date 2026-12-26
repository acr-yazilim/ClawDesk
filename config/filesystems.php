<?php

// Dosya deposu (11.10.2026, Aydın: "JuiceFS'ten kurtul"; desen navlu-koop / haydi-spora): AWS_BUCKET doluysa
// local, public ve downloads diskleri aynı özel bucket'ta önekli S3'tür (private/, public/, downloads/); boşsa
// (test, geliştirme) yerel klasör. Bucket storage/app ağacının aynasıdır: önek = diskin storage/app altındaki klasörü.
// Bucket ve nesneler herkese AÇILMAZ; public diskindeki iş görselini yalnız yetkili uçlar verir (App\Services\TodoImages).
$s3 = fn (string $root): array => [
    'driver' => 's3',
    'key' => env('AWS_ACCESS_KEY_ID'),
    'secret' => env('AWS_SECRET_ACCESS_KEY'),
    'region' => env('AWS_DEFAULT_REGION'),
    'bucket' => env('AWS_BUCKET'),
    'endpoint' => env('AWS_ENDPOINT'),
    'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
    'root' => $root,
    'visibility' => 'private',
    'throw' => true,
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

        'local' => env('AWS_BUCKET') ? $s3('private') : [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            // false: true olunca Laravel /storage/{path} rotasını bu (özel) disk için açar, imzasız isteğe 403 verir
            // ve public görsel rotasını (StorageFileController) gölgeler. Uygulama temporaryUrl kullanmıyor.
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        // İndirme paketleri (dmg, tar.gz): DownloadController verir, scripts/build-downloads.sh yükler (indirme:yukle).
        'downloads' => env('AWS_BUCKET') ? $s3('downloads') : [
            'driver' => 'local',
            'root' => storage_path('app/downloads'),
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        'public' => env('AWS_BUCKET') ? $s3('public') : [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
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

    // Yalnız yerel kipte: S3 kipinde public/storage bağı olmamalı (varsa nginx eski yerel dosyayı verir).
    // Yayın kancası bağ yoksa storage:link koşar; S3 kipinde bu liste boş olduğu için bağ kurulmaz.
    'links' => env('AWS_BUCKET') ? [] : [
        public_path('storage') => storage_path('app/public'),
    ],

];
