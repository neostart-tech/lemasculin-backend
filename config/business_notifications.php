<?php

return [
    /*
     * The outbox itself provides retry semantics, so deliveries from
     * BusinessNotificationOutboxProcessor are not queued again through
     * Laravel's queue subsystem.
     */
    'max_attempts' => (int) env(
        'BUSINESS_NOTIFICATION_MAX_ATTEMPTS',
        3
    ),

    'retry_seconds' => (int) env(
        'BUSINESS_NOTIFICATION_RETRY_SECONDS',
        60
    ),

    /*
     * A processing row older than this threshold is considered abandoned
     * by a crashed worker and becomes eligible for controlled recovery.
     */
    'processing_timeout_seconds' => (int) env(
        'BUSINESS_NOTIFICATION_PROCESSING_TIMEOUT_SECONDS',
        300
    ),

    'whatsapp' => [
        'payment_received' => [
            'template_name' => env(
                'WHATSAPP_PAYMENT_RECEIVED_TEMPLATE',
                'payment_received'
            ),
            'language' => env(
                'WHATSAPP_PAYMENT_RECEIVED_LANGUAGE',
                'fr'
            ),
        ],

        'order_paid' => [
            'template_name' => env(
                'WHATSAPP_ORDER_PAID_TEMPLATE',
                'order_paid'
            ),
            'language' => env(
                'WHATSAPP_ORDER_PAID_LANGUAGE',
                'fr'
            ),
        ],
    ],
];
