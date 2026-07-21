<?php

namespace App\Services;

use App\Models\Salon;
use Illuminate\Http\Request;
use LogicException;

class CurrentSalon
{
    private ?Salon $salon = null;

    public function set(?Salon $salon): void
    {
        $this->salon = $salon;
    }

    public function get(): Salon
    {
        if (!$this->salon) {
            throw new LogicException('Aucun salon courant n’a été résolu.');
        }

        return $this->salon;
    }

    public function getOrNull(): ?Salon
    {
        return $this->salon;
    }

    public function id(): ?int
    {
        return $this->salon?->getKey();
    }

    public function forRequest(Request $request): Salon
    {
        $userSalonId = $request->user()?->salon_id;

        if ($userSalonId) {
            return Salon::query()->findOrFail($userSalonId);
        }

        return $this->get();
    }
}
