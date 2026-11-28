<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME', 'Laravel'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    /*
    |--------------------------------------------------------------------------
    | Frontend URL
    |--------------------------------------------------------------------------
    |
    | Base URL of the web SPA (frontend/apps/next) -- used to build links
    | sent by email (invitation, password recovery) that point back at the
    | frontend, not this API. See UserInvitationNotification.
    |
    */

    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),

    /*
    |--------------------------------------------------------------------------
    | Platform Admin Password
    |--------------------------------------------------------------------------
    |
    | Password de la cuenta ADMINISTRADOR real del proyecto
    | (luisdelahoz0@gmail.com), usada por
    | {@see \Database\Seeders\PlatformAdminSeeder} para poder recrearla tras
    | un reset de la BD de desarrollo. Deliberadamente NO tiene un valor por
    | defecto: un password real nunca debe vivir en código versionado (ver
    | incidente 2026-07-16), así que el seeder debe fallar de forma explícita
    | si esta variable no está seteada en el .env, en vez de generar/usar
    | una password impredecible o vacía.
    |
    */

    'platform_admin_password' => env('PLATFORM_ADMIN_PASSWORD'),

    // Contraseña inicial de las cuentas de los socios de EcoLink
    // (PlatformPartnersSeeder, solo local/testing/staging).
    'platform_partners_password' => env('PLATFORM_PARTNERS_PASSWORD'),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    'timezone' => 'UTC',

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    // EcoLink es un producto en español (Colombia): el idioma por defecto es
    // `es`, no `en`. Se cambia el DEFAULT del `env()` y no solo el `.env`,
    // para que un entorno donde `APP_LOCALE` no esté definida (staging,
    // producción) no vuelva a servir los mensajes de validación en inglés.
    // Traducciones en `lang/es/`.
    'locale' => env('APP_LOCALE', 'es'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'es'),

    // `faker_locale` se deja en inglés a propósito: solo alimenta factories y
    // seeders (datos de prueba), no textos que vea el usuario.
    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
