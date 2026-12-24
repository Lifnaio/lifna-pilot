<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    // Each Pilot installation registers its own Atlassian OAuth 2.0 app; see docs/jira.md.
    'atlassian' => [
        'client_id' => env('ATLASSIAN_CLIENT_ID'),
        'client_secret' => env('ATLASSIAN_CLIENT_SECRET'),
        'auth_url' => env('ATLASSIAN_AUTH_URL', 'https://auth.atlassian.com'),
        'api_url' => env('ATLASSIAN_API_URL', 'https://api.atlassian.com'),
        // Optional Forge app that gives Pilot its own user in Jira; see docs/jira.md and forge/.
        'forge_app_id' => env('ATLASSIAN_FORGE_APP_ID'),
        'forge_install_url' => env('ATLASSIAN_FORGE_INSTALL_URL'),
        'forge_jwks_url' => env('ATLASSIAN_FORGE_JWKS_URL', 'https://forge.cdn.prod.atlassian-dev.net/.well-known/jwks.json'),
    ],

    // Each Pilot installation registers its own Figma OAuth app; see docs/figma.md.
    'figma' => [
        'client_id' => env('FIGMA_CLIENT_ID'),
        'client_secret' => env('FIGMA_CLIENT_SECRET'),
        'web_url' => env('FIGMA_WEB_URL', 'https://www.figma.com'),
        'api_url' => env('FIGMA_API_URL', 'https://api.figma.com'),
    ],

    // Each Pilot installation registers its own GitHub App; see docs/github-app.md.
    'github' => [
        'app_id' => env('GITHUB_APP_ID'),
        'app_slug' => env('GITHUB_APP_SLUG'),
        'client_id' => env('GITHUB_APP_CLIENT_ID'),
        'client_secret' => env('GITHUB_APP_CLIENT_SECRET'),
        // PEM, or the PEM base64-encoded for hosts that can't store multi-line values.
        'private_key' => env('GITHUB_APP_PRIVATE_KEY'),
        'webhook_secret' => env('GITHUB_APP_WEBHOOK_SECRET'),
        'api_url' => env('GITHUB_API_URL', 'https://api.github.com'),
        'web_url' => env('GITHUB_WEB_URL', 'https://github.com'),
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

];
