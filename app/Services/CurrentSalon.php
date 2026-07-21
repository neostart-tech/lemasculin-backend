<?php

namespace App\Services;

use App\Models\Salon;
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
}
