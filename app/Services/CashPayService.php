<?php

namespace App\Services;

use App\Models\Gateway;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;

class CashPayService
{
    /**
     * Récupère et stocke en cache le token OAuth
     */
    private function getAccessToken(): string
    {
        return Cache::remember('semoa_token', 3500, function () {
            $res = $this->http()->post(
                config('services.cashpay.url') . '/auth',
                [
                'username' => config('services.cashpay.username'),
                'password' => config('services.cashpay.password'),
                'client_id' => config('services.cashpay.client_id'),
                    'client_secret' => config(
                        'services.cashpay.client_secret'
                    ),
                ]
            )->throw()->json();

            return $res['access_token'];
        });
    }

    /**
     * Build a bounded HTTP request for every CashPay call.
     *
     * No automatic retry is configured here. In particular, order creation
     * must not be replayed unless CashPay documents an idempotency contract.
     */
    private function http(): PendingRequest
    {
        $connectTimeout = max(
            1,
            (int) config(
                'services.cashpay.connect_timeout',
                5
            )
        );

        $timeout = max(
            $connectTimeout,
            (int) config(
                'services.cashpay.timeout',
                15
            )
        );

        return Http::connectTimeout($connectTimeout)
            ->timeout($timeout);
    }

    /**
     * Prépare les headers signés pour les requêtes CashPay
     */
    private function signedHeaders(): array
    {
        $login = config('services.cashpay.login');
        $apiKey = config('services.cashpay.apikey');
        $apiReference = config('services.cashpay.apireference');
        $salt = random_int(100000, 999999999);
        $apiSecure = hash('sha256', $login . $apiKey . $salt);

        return [
            'Authorization' => 'Bearer ' . $this->getAccessToken(),
            'login' => $login,
            'apireference' => $apiReference,
            'salt' => $salt,
            'apisecure' => $apiSecure,
            'Content-Type' => 'application/json',
        ];
    }

    /**
     * Crée une commande CashPay
     */
    public function createOrder(int $amount, string $phone, int $gatewayId)
    {
        $payload = [
            "amount" => $amount,
            "client" => ["phone" => $phone],
            "gateway_id" => $gatewayId,
            "callback_url" => config('app.url') . '/api/paiements/callback',
            "redirect_url" => config('services.cashpay.redirect_url') . '/payment/return',
        ];

        return $this->http()->withHeaders($this->signedHeaders())
            ->post(config('services.cashpay.url') . '/orders', $payload)
            ->throw()
            ->json();
    }

    public function getlistOrders()
    {
        return $this->http()->withHeaders($this->signedHeaders())
            ->get(config('services.cashpay.url') . '/orders')
            ->throw()
            ->json();
    }

    /**
     * Récupère les gateways disponibles
     */
    public function getGateways()
    {
        return $this->http()->withHeaders($this->signedHeaders())
            ->get(config('services.cashpay.url') . '/gateways')
            ->throw()
            ->json();
    }

    public function syncGateways(): void
    {
        $gateways = $this->getGateways();

        DB::transaction(function () use ($gateways): void {
            Gateway::query()->update([
                'actif' => false,
            ]);

            foreach ($gateways as $gateway) {
                Gateway::updateOrCreate(
                    [
                        'semoa_id' => $gateway['id'],
                    ],
                    [
                        'reference' => $gateway['reference'],
                        'libelle' => $gateway['libelle'],
                        'methode' => $gateway['methode'],
                        'psp' => $gateway['psp']['libelle'] ?? null,
                        'logo_url' => (
                            $gateway['psp']['logo_url'] ?? null
                        ),
                        'actif' => true,
                    ]
                );
            }
        });
    }
}
