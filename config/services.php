
<?php

return [

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
        'path' => env('MAILGUN_PATH'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'dograh' => [
        'api_key' => env('DOGRAH_API_KEY'),
        'base_url' => env('DOGRAH_API_BASE_URL', 'https://api.dograh.com'),
        'agent_id' => env('DOGRAH_DEFAULT_AGENT_ID'),
        'caller_id' => env('DOGRAH_CALLER_ID'),
        'webhook_secret' => env('DOGRAH_WEBHOOK_SECRET'),
    ],

    'meta' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        'redirect' => env(
            'META_REDIRECT_URI',
            'https://crm.digilytixs.com/integrations/meta/callback'
        ),
        'verify_token' => env('META_WEBHOOK_VERIFY_TOKEN'),
        'business_id' => env('META_BUSINESS_ID'),
        'graph_version' => env('META_GRAPH_VERSION', 'v27.0'),
    ],

];
