<?php

namespace App\Console\Commands;

use App\Payments\FakeWebhook;
use Illuminate\Console\Command;

class PaymentsFake extends Command
{
    protected $signature = 'payments:fake {reference} {outcome : success ou failure}';

    protected $description = 'Simule la notification du faux prestataire pour une référence de paiement';

    public function handle(): int
    {
        if (! in_array($this->argument('outcome'), ['success', 'failure'], true)) {
            $this->error('Le résultat doit être success ou failure.');

            return self::INVALID;
        }
        $res = FakeWebhook::send($this->argument('reference'), $this->argument('outcome') === 'success' ? 'succeeded' : 'failed');
        if (! $res) {
            $this->error('Référence inconnue.');

            return self::FAILURE;
        }
        $this->info('Webhook traité : '.($res->getData(true)['status'] ?? $res->getStatusCode()));

        return $res->isSuccessful() ? self::SUCCESS : self::FAILURE;
    }
}
