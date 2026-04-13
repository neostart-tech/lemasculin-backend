<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CommandeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'prix_total' => $this->prix_total,
            'statut' => $this->statut,
            'created_at' => $this->created_at,
            'user' => $this->whenLoaded('user'),
            'detail_commandes' => $this->whenLoaded('detailcommandes'),
            'paiements' => PaiementResource::collection($this->whenLoaded('paiements')),
        ];
    }
}
