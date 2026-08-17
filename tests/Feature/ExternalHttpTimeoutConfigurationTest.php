<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExternalHttpTimeoutConfigurationTest extends TestCase
{
    public function test_cashpay_has_explicit_configurable_timeouts_without_retry(): void
    {
        $service = file_get_contents(
            app_path('Services/CashPayService.php')
        );

        $config = file_get_contents(
            config_path('services.php')
        );

        $env = file_get_contents(
            base_path('.env.example')
        );

        $this->assertIsString($service);
        $this->assertIsString($config);
        $this->assertIsString($env);

        $this->assertStringContainsString(
            'Http::connectTimeout($connectTimeout)',
            $service
        );

        $this->assertStringContainsString(
            '->timeout($timeout)',
            $service
        );

        $this->assertStringNotContainsString(
            '->retry(',
            $service
        );

        $this->assertStringContainsString(
            "'CASHPAY_CONNECT_TIMEOUT'",
            $config
        );

        $this->assertStringContainsString(
            "'CASHPAY_TIMEOUT'",
            $config
        );

        $this->assertStringContainsString(
            'CASHPAY_CONNECT_TIMEOUT=5',
            $env
        );

        $this->assertStringContainsString(
            'CASHPAY_TIMEOUT=15',
            $env
        );
    }

    public function test_meta_whatsapp_has_explicit_configurable_timeouts(): void
    {
        $provider = file_get_contents(
            app_path(
                'Services/Notifications/WhatsApp/'
                .'MetaWhatsAppProvider.php'
            )
        );

        $config = file_get_contents(
            config_path('whatsapp.php')
        );

        $env = file_get_contents(
            base_path('.env.example')
        );

        $this->assertIsString($provider);
        $this->assertIsString($config);
        $this->assertIsString($env);

        $this->assertStringContainsString(
            '->connectTimeout(',
            $provider
        );

        $this->assertStringContainsString(
            '->timeout(',
            $provider
        );

        $this->assertStringContainsString(
            "'WHATSAPP_CONNECT_TIMEOUT'",
            $config
        );

        $this->assertStringContainsString(
            "'WHATSAPP_TIMEOUT'",
            $config
        );

        $this->assertStringContainsString(
            'WHATSAPP_CONNECT_TIMEOUT=5',
            $env
        );

        $this->assertStringContainsString(
            'WHATSAPP_TIMEOUT=15',
            $env
        );
    }

    public function test_timeout_helpers_clamp_non_positive_values(): void
    {
        $cash = file_get_contents(
            app_path('Services/CashPayService.php')
        );

        $whatsapp = file_get_contents(
            app_path(
                'Services/Notifications/WhatsApp/'
                .'MetaWhatsAppProvider.php'
            )
        );

        $this->assertStringContainsString(
            'max(',
            $cash
        );

        $this->assertStringContainsString(
            'max(',
            $whatsapp
        );
    }
}
