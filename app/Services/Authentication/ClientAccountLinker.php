<?php

namespace App\Services\Authentication;

use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class ClientAccountLinker
{
    public function linkVerifiedPhone(User $user): ?Client
    {
        return DB::transaction(
            function () use ($user): ?Client {
                $lockedUser = User::query()
                    ->whereKey($user->id)
                    ->lockForUpdate()
                    ->first();

                if (!$lockedUser) {
                    return null;
                }

                if (
                    !$lockedUser->active
                    || $lockedUser->role !== 'client'
                    || $lockedUser->phone_verified_at === null
                    || !is_string($lockedUser->phone_normalized)
                    || $lockedUser->phone_normalized === ''
                ) {
                    return null;
                }

                /*
                 * Un compte déjà rattaché conserve toujours son Client.
                 * Cette branche est évaluée avant toute recherche par
                 * identité afin d'éviter un transfert implicite.
                 */
                $existing = Client::query()
                    ->where('salon_id', $lockedUser->salon_id)
                    ->where('user_id', $lockedUser->id)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    return $existing;
                }

                /*
                 * Le téléphone vérifié constitue ici l'unique identité
                 * autorisée pour un rattachement automatique. L'email seul
                 * n'est volontairement jamais utilisé.
                 */
                $candidate = Client::query()
                    ->where('salon_id', $lockedUser->salon_id)
                    ->where(
                        'phone_normalized',
                        $lockedUser->phone_normalized
                    )
                    ->lockForUpdate()
                    ->first();

                if (
                    !$candidate
                    || $candidate->user_id !== null
                ) {
                    return null;
                }

                $candidate->user_id = $lockedUser->id;
                $candidate->save();

                return $candidate->fresh();
            },
            3
        );
    }
}
