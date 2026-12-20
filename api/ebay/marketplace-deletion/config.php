<?php
// Generated settings come from the environment (see docker/api-entrypoint.sh and .env).
return [
    'verification_token' => (string)getenv('EBAY_MARKETPLACE_DELETION_VERIFICATION_TOKEN'),
    'endpoint' => (string)getenv('EBAY_MARKETPLACE_DELETION_ENDPOINT'),
    'forward_token' => (string)getenv('SMART_API_TOKEN'),
    'queue_token' => (string)getenv('SMART_API_TOKEN'),
    'agent_mode' => 'off',
    'agent_url' => '',
    'agent_timeout_sec' => 2,
    'queue_dir' => __DIR__ . '/queue',
];
