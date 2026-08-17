<?php

namespace App\Contracts\Authentication;

use App\Models\User;

interface AuthenticationCodeDeliveryChannel
{
    public function channel(): string;

    public function deliver(
        User $user,
        string $purpose,
        string $destination,
        string $plainCode
    ): void;
}
