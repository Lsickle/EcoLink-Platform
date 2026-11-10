<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
    | Spec 012b (research R1.1, R10): mapa, sugerencia de coordenadas, km y
    | "Sugerir orden" detrás de adaptadores intercambiables (FR-020). Las
    | claves viven SOLO aquí (FR-021): nunca en `NEXT_PUBLIC_*` ni en una
    | respuesta. Sin `ORS_API_KEY`, km y optimización quedan "no disponible".
    */
    'geo' => [
        'geocoder' => env('GEOCODER_PROVIDER', 'nominatim'),   // nominatim | fake
        'routing' => env('ROUTING_PROVIDER', 'ors'),            // ors | fake
        'optimizer' => env('ROUTE_OPTIMIZER_PROVIDER', 'ors'),  // ors | fake
        'pickup_service_minutes' => (int) env('ROUTE_PICKUP_SERVICE_MINUTES', 20),
        'unload_service_minutes' => (int) env('ROUTE_UNLOAD_SERVICE_MINUTES', 20),
        // Puntos máximos del mapa de pendientes (contracts "pending-items/map").
        'pending_map_limit' => (int) env('PENDING_MAP_LIMIT', 1000),
        // Solo local (quickstart 16): unavailable | quota | timeout | rejected.
        'fake_mode' => env('FAKE_ROUTING_MODE'),
        // M3 (revisión de seguridad 2026-11-10): confirmaciones de ubicación
        // por minuto y por usuario (throttle `branch-location-confirm`).
        'confirm_per_minute' => (int) env('GEO_CONFIRM_PER_MINUTE', 20),
        // B1 (revisión de seguridad 2026-11-10): búsquedas al buscador por
        // minuto y por ORGANIZACIÓN (todos sus usuarios juntos), para que una
        // sola no acapare el throttle global de 1 consulta/s de Nominatim.
        'geocoding_per_minute_per_org' => (int) env('GEO_GEOCODING_PER_MINUTE_PER_ORG', 30),
        // M2 (revisión de seguridad 2026-11-10): topes DIARIOS por
        // organización sobre la cuota gratuita compartida (ORS: 2.000
        // Directions y 500 Optimization al día; Nominatim: 1 consulta/s y
        // sin uso masivo). Superarlos es 503 "no disponible, intente mañana".
        'daily_limits' => [
            'km' => (int) env('GEO_DAILY_KM_PER_ORG', 150),                     // POST /collection-routes/{id}/km
            'km_jobs' => (int) env('GEO_DAILY_KM_JOBS_PER_ORG', 400),           // cálculos de km en cola (guardados y recálculos)
            'suggest_order' => (int) env('GEO_DAILY_SUGGEST_ORDER_PER_ORG', 40), // POST /collection-routes/{id}/suggest-order
            'geocoding' => (int) env('GEO_DAILY_GEOCODING_PER_ORG', 300),       // location/suggest + geocoding/search
        ],
    ],

    'nominatim' => [
        'base_url' => env('NOMINATIM_BASE_URL', 'https://nominatim.openstreetmap.org'),
        'user_agent' => env('NOMINATIM_USER_AGENT', 'EcoLink360/1.0'),
        'email' => env('NOMINATIM_CONTACT_EMAIL'),
        'min_interval_ms' => (int) env('NOMINATIM_MIN_INTERVAL_MS', 1100),
        'timeout' => (int) env('NOMINATIM_TIMEOUT', 5),
    ],

    'ors' => [
        // M2 (a): `api.openrouteservice.org` está deprecado para Directions y
        // Matrix. La optimización NO responde bajo el prefijo nuevo
        // (verificado 2026-11-10, 404): tiene su propia URL base, la de VROOM
        // en HeiGIT (`POST {base}/optimization` respondió 200 el 2026-11-10).
        'base_url' => env('ORS_BASE_URL', 'https://api.heigit.org/openrouteservice'),
        'optimization_base_url' => env('ORS_OPTIMIZATION_BASE_URL', 'https://api.heigit.org/vroom/v0'),
        'api_key' => env('ORS_API_KEY'),
        'profile' => env('ORS_PROFILE', 'driving-hgv'),
        'directions_timeout' => (int) env('ORS_DIRECTIONS_TIMEOUT', 8),
        'optimization_timeout' => (int) env('ORS_OPTIMIZATION_TIMEOUT', 12),
        'max_waypoints' => (int) env('ORS_MAX_WAYPOINTS', 50),
        'max_optimization_stops' => (int) env('ORS_MAX_OPTIMIZATION_STOPS', 34),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
