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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | HLS Proxy
    |--------------------------------------------------------------------------
    |
    | When using nginx reverse proxy to bypass browser 6-connection limit,
    | set HLS_PROXY_PREFIX=/hls and HLS_PROXY_DOMAINS in .env.
    |
    | Example:
    |   HLS_PROXY_PREFIX=/hls
    |   HLS_PROXY_DOMAINS="https://livepantau.semarangkota.go.id"
    |
    */
    'hls' => [
        'proxy_prefix' => env('HLS_PROXY_PREFIX'),
        'proxy_domains' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('HLS_PROXY_DOMAINS', ''))
        ))),
    ],

    'streams' => [
        'check_interval_seconds' => max(1, (int) env('STREAM_CHECK_INTERVAL_SECONDS', 20)),
        // Legacy/seed-only definitions for the initial stream_providers migration.
        // Runtime resolution reads the stream_providers table; manage providers in /admin.
        'providers' => [
            'pcctabessmg' => [
                'label' => 'PCC Tabes Semarang',
                'url_template' => env(
                    'PCCTABESSMG_URL_TEMPLATE',
                    'https://media.pcctabessmg.xyz:5443/LiveApp/streams/{stream_id}.m3u8'
                ),
            ],
            'pantausemar' => [
                'label' => 'Pantau Semar',
                'url_template' => env(
                    'PANTAUSEMAR_URL_TEMPLATE',
                    'https://livepantau.semarangkota.go.id/{stream_id}/video1_stream.m3u8'
                ),
            ],
            'mediamtx' => [
                'label' => 'MediaMTX Local',
                'url_template' => env('MEDIAMTX_URL_TEMPLATE', 'http://10.0.2.2:8888/{stream_id}/index.m3u8?cookieCheck=1'
                ),
            ],
        ],
    ],

    'cameras' => [
        'export_path' => env('CAMERAS_EXPORT_PATH', storage_path('app/public/cameras.json')),
        'allowed_hosts' => array_values(array_filter(array_map(
            'strtolower',
            array_map('trim', explode(',', (string) env('STREAM_URL_ALLOWED_HOSTS', '')))
        ))),
        // Opt-in destructive prune for CameraSeeder. Kept in config so it
        // still resolves when the config is cached in production.
        'seeder_prune' => filter_var(env('CAMERA_SEEDER_PRUNE', false), FILTER_VALIDATE_BOOLEAN),
    ],

];
