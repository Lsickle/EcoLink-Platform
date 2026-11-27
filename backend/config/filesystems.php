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

    // Spec 013 (R9): disco del manifiesto de cargue (ver `disks.manifests`).
    'manifests_disk' => 'manifests',

    // Spec 001 (R3): disco del Excel de la carga masiva (ver `disks.bulk_imports`).
    'bulk_imports_disk' => 'bulk_imports',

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

        // Spec 013 (research R9, T006): PDF y firmas del manifiesto de cargue.
        // `MANIFEST_DISK=local` (por defecto) guarda en storage/app/private;
        // en producción, `MANIFEST_DISK=s3` con un bucket privado (deuda:
        // versionado y Object Lock). `files.storage_provider` guarda
        // 'manifests', así que cambiar de driver es solo configuración.
        'manifests' => env('MANIFEST_DISK', 'local') === 's3' ? [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('MANIFEST_BUCKET', env('AWS_BUCKET')),
            // Proveedores compatibles con S3 (p. ej. Cloudflare R2) necesitan
            // endpoint propio; en AWS se deja vacío.
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'visibility' => 'private',
            'throw' => true,
            'report' => true,
        ] : [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => false,
            'throw' => true,
            'report' => true,
        ],

        // Spec 001 (research R3, R10.8, T005): Excel subido para la carga
        // masiva de Generadores, transitorio (la purga lo borra a los 30 días).
        // `BULK_IMPORT_DISK=local` (por defecto) guarda en
        // storage/app/private/bulk-imports; en producción, `BULK_IMPORT_DISK=s3`
        // con un bucket o prefijo propio, privado, SIN versionado ni Object Lock
        // y con regla de ciclo de vida de 30 días (tarea de despliegue). Nunca
        // se sirve por URL.
        'bulk_imports' => env('BULK_IMPORT_DISK', 'local') === 's3' ? [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('BULK_IMPORT_BUCKET', env('AWS_BUCKET')),
            // Proveedores compatibles con S3 (p. ej. Cloudflare R2) necesitan
            // endpoint propio; en AWS se deja vacío.
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            // Spec 001 R10.8: prefijo propio, para que la limpieza nunca vea
            // archivos de otros módulos si el bucket se comparte.
            'root' => env('BULK_IMPORT_PREFIX', 'bulk-imports'),
            'visibility' => 'private',
            'throw' => true,
            'report' => true,
        ] : [
            'driver' => 'local',
            'root' => storage_path('app/private/bulk-imports'),
            'serve' => false,
            'visibility' => 'private',
            'throw' => true,
            'report' => true,
        ],

        'public' => [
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

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
