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

    'paths' => ['*'],

    'allowed_methods' => ['*'],


    'allowed_origins' => [
        'http://localhost:5173',
        'https://agri-connect-sooty.vercel.app'
    ],



    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['*'],

    // Backend decision SP6 (2026-12-20): cache preflight OPTIONS answers (seconds) so every
    // authorized call doesn't pay a separate round trip.
    'max_age' => 600,

    'supports_credentials' => true,

];
