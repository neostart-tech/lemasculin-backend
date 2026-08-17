<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PaiementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'commande_id' => $this->order_id,
            'reservation_id' => $this->reservation_id,
            'moyen_paiement' => $this->payment_method,
            'fournisseur_paiement' => $this->payment_provider,
            'reference_transaction' => $this->transaction_id,
            'montant' => $this->amount,
            'statut' => $this->status,
            'created_at' => $this->created_at,
            'commande' => new CommandeResource(
                $this->whenLoaded('order')
            ),
        ];
    }
}
