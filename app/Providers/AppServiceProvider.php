<?php

namespace App\Providers;

use App\Support\PhoneNormalizer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(
            \App\Services\CurrentSalon::class,
            function () {
                return new \App\Services\CurrentSalon();
            }
        );
    }

    public function boot(): void
    {
        Schema::defaultStringLength(191);

        RateLimiter::for(
            'auth-login',
            function (Request $request): Limit {
                return Limit::perMinute(5)->by(
                    $this->authenticationKey($request)
                );
            }
        );

        RateLimiter::for(
            'auth-recovery',
            function (Request $request): Limit {
                return Limit::perMinute(5)->by(
                    $this->authenticationKey($request)
                );
            }
        );
    }

    private function authenticationKey(
        Request $request
    ): string {
        $header = (string) config(
            'salons.header',
            'X-Salon-Slug'
        );

        $salon = mb_strtolower(
            trim((string) $request->header($header))
        );

        $rawIdentifier = trim(
            (string) $request->input('email')
        );

        if (
            filter_var(
                $rawIdentifier,
                FILTER_VALIDATE_EMAIL
            )
        ) {
            $identifier = mb_strtolower(
                $rawIdentifier
            );
        } else {
            $normalizedPhone = PhoneNormalizer::normalize(
                $rawIdentifier
            );

            $identifier = $normalizedPhone !== ''
                ? $normalizedPhone
                : mb_strtolower($rawIdentifier);
        }

        return implode('|', [
            $salon !== '' ? $salon : 'default',
            $identifier !== '' ? $identifier : 'anonymous',
            (string) $request->ip(),
        ]);
    }
}
