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
            'commande_id' => $this->commande_id,
            'reservation_id' => $this->reservation_id,
            'moyen_paiement' => $this->moyen_paiement,
            'reference_transaction' => $this->reference_transaction,
            'montant' => $this->montant,
            'statut' => $this->statut,
            'created_at' => $this->created_at,
            'commande' => new CommandeResource($this->whenLoaded('commande')),
        ];
    }
}
