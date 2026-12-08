<?php

return [
    'api_tokens' => 'API tokens',
    'integrations' => 'Integrations',
    'create_token' => 'Create token',
    'token_name' => 'Token name',
    'token_name_help' => 'For example the name of the app or integration that will use it.',
    'created' => 'Token created.',
    'revoked' => 'Token revoked.',
    'confirm_revoke' => 'Revoke this token? Apps using it will stop working immediately.',
    'revoke' => 'Revoke',
    'created_at' => 'Created',
    'expires_at' => 'Expires',
    'no_tokens' => 'You have no active tokens.',
    'copy_now' => 'Copy this token now. It will not be shown again.',
    'usage_help' => 'Send it as a header: Authorization: Bearer <token>. Requests act as you, with your permissions and locations. Base URL: :url',
    'not_configured' => 'API tokens are not set up on this server yet. An administrator needs to run: php artisan passport:install',
    'endpoints' => 'Available endpoints',
];
