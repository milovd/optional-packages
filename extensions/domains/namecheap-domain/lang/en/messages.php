<?php

return [
    'settings' => [
        'api_user' => 'Namecheap API user',
        'api_user_help' => 'The API user allowed to access this Namecheap account.',
        'api_key' => 'Namecheap API key',
        'api_key_help' => 'Stored encrypted and never shown again after saving.',
        'username' => 'Namecheap account username',
        'username_help' => 'The Namecheap username used for API requests.',
        'client_ip' => 'Allowlisted client IP',
        'client_ip_help' => 'The public IPv4 address of this server, allowlisted in the Namecheap API settings. Namecheap accepts IPv4 only.',
        'sandbox' => 'Use Namecheap sandbox',
        'sandbox_help' => 'Sends requests to api.sandbox.namecheap.com, for a Namecheap sandbox account. Turn off for live registrations.',
    ],
    'health' => [
        'ok' => 'Namecheap accepted the credentials and answered an availability check.',
        'unavailable' => 'Namecheap is not configured or rejected the request. Check the credentials and allowlisted IP.',
    ],
];
