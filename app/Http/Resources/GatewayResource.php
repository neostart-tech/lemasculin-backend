<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GatewayResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'semoa_id' => $this->semoa_id,
            'reference' => $this->reference,
            'libelle' => $this->libelle,
            'methode' => $this->methode,
            'psp' => $this->psp,
            'logo_url' => $this->logo_url,
            'actif' => (bool) $this->actif,
        ];
    }
}
