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

        if ($userSalonId !== null) {
            /*
             * An authenticated identity is permanently anchored to its own
             * salon. A client-supplied salon header or host must never move
             * that token into another tenant.
             */
            $salon = $this->salon;

            if (
                !$salon
                || (int) $salon->getKey() !== (int) $userSalonId
            ) {
                $salon = Salon::query()->findOrFail(
                    $userSalonId
                );
            }

            /*
             * Keep the scoped service and request attributes aligned with
             * the authenticated tenant for downstream services.
             */
            $this->set($salon);
            $request->attributes->set(
                'salon',
                $salon
            );
            $request->attributes->set(
                'salon_id',
                $salon->getKey()
            );

            return $salon;
        }

        return $this->get();
    }
}
