<?php

return [
    /*
     * Transport selected by the application. The provider binding will be
     * introduced only when WhatsApp delivery is connected to authentication.
     */
    'provider' => env(
        'WHATSAPP_PROVIDER',
        'meta'
    ),

    /*
     * Keep the Graph API endpoint and version configurable so deployments can
     * upgrade Meta versions without changing application code.
     */
    'api_url' => env(
        'WHATSAPP_API_URL',
        'https://graph.facebook.com'
    ),

    'graph_version' => env(
        'WHATSAPP_GRAPH_VERSION'
    ),

    'access_token' => env(
        'WHATSAPP_ACCESS_TOKEN'
    ),

    'phone_number_id' => env(
        'WHATSAPP_PHONE_NUMBER_ID'
    ),

    /*
     * Bound synchronous Graph API calls. Authentication OTP delivery and
     * outbox processing must fail predictably instead of blocking a worker.
     */
    'connect_timeout' => (int) env(
        'WHATSAPP_CONNECT_TIMEOUT',
        5
    ),

    'timeout' => (int) env(
        'WHATSAPP_TIMEOUT',
        15
    ),

    /*
     * The authentication template must already exist and be approved by the
     * WhatsApp provider. Keep its identifier deployment-specific.
     */
    'authentication' => [
        'template_name' => env(
            'WHATSAPP_AUTH_TEMPLATE_NAME'
        ),

        'language' => env(
            'WHATSAPP_AUTH_TEMPLATE_LANGUAGE',
            'fr'
        ),
    ],
];
