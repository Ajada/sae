<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    // PR 6: sem curinga. Com supports_credentials=true, '*' refletiria qualquer origem com cookies/credenciais.
    // Origens: FRONTEND_URL + lista explícita CORS_ALLOWED_ORIGINS (separada por vírgulas) e, SOMENTE em
    // APP_ENV local/testing, o servidor de desenvolvimento do Vite (localhost/127.0.0.1:5173).
    'allowed_origins' => array_values(array_unique(array_filter(array_map('trim', array_merge(
        [(string) env('FRONTEND_URL', '')],
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', '')),
        in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)
            ? ['http://localhost:5173', 'http://127.0.0.1:5173'] : [],
    ))))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
