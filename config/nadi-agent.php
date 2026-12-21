<?php

return [
    'central_url' => 'https://nadi.pesantrenalirsyad.org',

    'agent_version' => '0.7.0',

    /* Local Bridge routes stay disabled until Central registration exists. */
    'enabled' => false,

    'route' => [
        'prefix' => '_nadi/v1',
        'middleware' => ['api'],
        'throttle' => '60,1',
    ],

    'activation_state_file' => null,

    'activation_application_id' => null,

    'activation_application_key' => null,

    'control_poll_interval_seconds' => 60,

    'telemetry_push_interval_seconds' => 60,

    'logs' => [
        'application' => [
            'max_entries' => 50,
            'max_bytes' => 1048576,
        ],
    ],

    'database' => [
        'cache_seconds' => 10,
    ],

    'info' => [
        'application_name' => env('APP_NAME', 'Laravel'),
        'environment' => env('APP_ENV', 'production'),
    ],
];
