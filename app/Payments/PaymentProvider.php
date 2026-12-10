<?php

namespace App\Payments;

use App\Models\Order;
use Illuminate\Http\Request;

/** Contrat d'un prestataire de paiement : seul ce fichier-ci est connu du reste de l'application. */
interface PaymentProvider
{
    /** Nom court stocké dans payments.provider. */
    public function name(): string;

    /** Ouvre un paiement pour la commande et donne la référence + la page de paiement. */
    public function initiate(Order $order, string $method): PaymentInit;

    /** Vérifie la signature et lit la notification ; null si la requête n'est pas authentique ou illisible. */
    public function verifyWebhook(Request $request): ?PaymentEvent;
}
