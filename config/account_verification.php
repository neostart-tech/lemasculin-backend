<?php

return [
    'code_length' => (int) env(
        'AUTH_CODE_LENGTH',
        6
    ),

    'expires_minutes' => (int) env(
        'AUTH_CODE_EXPIRES_MINUTES',
        10
    ),

    'max_attempts' => (int) env(
        'AUTH_CODE_MAX_ATTEMPTS',
        5
    ),

    'resend_cooldown_seconds' => (int) env(
        'AUTH_CODE_RESEND_COOLDOWN_SECONDS',
        60
    ),

    'max_resends' => (int) env(
        'AUTH_CODE_MAX_RESENDS',
        5
    ),
];
