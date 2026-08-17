<?php

namespace App\Contracts\Notifications;

interface WhatsAppProviderInterface
{
    /**
     * Send an approved WhatsApp message template.
     *
     * @param array<int, array<string, mixed>> $components
     */
    public function sendTemplate(
        string $recipient,
        string $templateName,
        string $language,
        array $components = []
    ): string;
}
