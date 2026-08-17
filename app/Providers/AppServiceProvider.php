<?php

namespace App\Providers;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Services\Notifications\WhatsApp\MetaWhatsAppProvider;
use App\Support\PhoneNormalizer;
use LogicException;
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

        /*
         * Resolve the WhatsApp transport lazily so tests and deployments may
         * change configuration before the provider is first requested.
         */
        $this->app->bind(
            WhatsAppProviderInterface::class,
            function ($app): WhatsAppProviderInterface {
                $provider = strtolower(
                    trim(
                        (string) config(
                            'whatsapp.provider',
                            'meta'
                        )
                    )
                );

                return match ($provider) {
                    'meta' => $app->make(
                        MetaWhatsAppProvider::class
                    ),

                    default => throw new LogicException(
                        'Unsupported WhatsApp provider.'
                    ),
                };
            }
        );
    }

    public function boot(): void
    {
        $this->guardTestingDatabase();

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
                /*
                 * Recovery is limited by tenant context and source IP.
                 * Caller-controlled identities are intentionally excluded so
                 * rotating email addresses or phone numbers cannot bypass the
                 * public recovery budget.
                 */
                return Limit::perMinute(5)->by(
                    $this->registrationKey($request)
                    .'|recovery'
                );
            }
        );

        RateLimiter::for(
            'auth-identity-change',
            function (Request $request): Limit {
                $user = $request->user();

                return Limit::perMinute(10)->by(
                    implode('|', [
                        $user
                            ? 'salon:'.$user->salon_id
                            : 'salon:anonymous',
                        $user
                            ? 'user:'.$user->getKey()
                            : 'user:anonymous',
                        (string) $request->ip(),
                    ])
                );
            }
        );

        RateLimiter::for(
            'auth-phone-verification',
            function (Request $request): Limit {
                $header = (string) config(
                    'salons.header',
                    'X-Salon-Slug'
                );

                $salon = mb_strtolower(
                    trim((string) $request->header($header))
                );

                $userId = $request->user()?->getKey();

                return Limit::perMinute(5)->by(
                    implode('|', [
                        $salon !== ''
                            ? $salon
                            : 'default',
                        $userId
                            ? 'user:'.$userId
                            : 'anonymous',
                        (string) $request->ip(),
                    ])
                );
            }
        );

        RateLimiter::for(
            'auth-registration',
            function (Request $request): Limit {
                return Limit::perMinute(5)->by(
                    $this->registrationKey($request)
                );
            }
        );

        RateLimiter::for(
            'auth-registration-verification-verify',
            function (Request $request): Limit {
                return Limit::perMinute(5)->by(
                    $this->registrationKey($request)
                    .'|registration-verification-verify'
                );
            }
        );

        RateLimiter::for(
            'auth-registration-verification-resend',
            function (Request $request): Limit {
                return Limit::perMinute(5)->by(
                    $this->registrationKey($request)
                    .'|registration-verification-resend'
                );
            }
        );
    }

    /**
     * Prevent destructive test commands from targeting a non-test database.
     *
     * PHPUnit may provide its own database configuration, while Artisan
     * commands executed with --env=testing rely on .env.testing. Keeping
     * this runtime guard in addition to environment configuration makes an
     * accidental test run against the development database fail closed.
     */
    private function guardTestingDatabase(): void
    {
        if (!$this->app->environment('testing')) {
            return;
        }

        $connection = (string) config(
            'database.default'
        );

        $driver = (string) config(
            "database.connections.{$connection}.driver"
        );

        $database = trim(
            (string) config(
                "database.connections.{$connection}.database"
            )
        );

        if (
            $driver === 'sqlite'
            && $database === ':memory:'
        ) {
            return;
        }

        $safeSuffix = preg_match(
            '/(?:_|-)(?:test|testing)$/i',
            $database
        ) === 1;

        if (
            $database === ''
            || !$safeSuffix
        ) {
            throw new LogicException(
                'Testing environment must use an explicitly named '
                .'test database.'
            );
        }
    }

    private function registrationKey(
        Request $request
    ): string {
        $header = (string) config(
            'salons.header',
            'X-Salon-Slug'
        );

        $salonHeader = $request->header($header);

        $salon = is_string($salonHeader)
            ? mb_strtolower(trim($salonHeader))
            : '';

        /*
         * Public registration is limited by tenant context and source IP,
         * not by caller-controlled identity fields. Otherwise an attacker
         * can rotate email addresses or phone numbers to bypass throttling.
         *
         * Keeping request body fields out of the limiter also guarantees
         * malformed arrays or objects are left to normal validation instead
         * of producing middleware-level type conversion errors.
         */
        return implode('|', [
            $salon !== ''
                ? $salon
                : 'default',
            (string) $request->ip(),
        ]);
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

        $rawValue = $request->input('email');

        $rawIdentifier = is_scalar($rawValue)
            ? trim((string) $rawValue)
            : '';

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
            $countryValue = $request->input(
                'phone_country'
            );

            $region = is_string($countryValue)
                ? strtoupper(trim($countryValue))
                : null;

            try {
                $normalizedPhone = PhoneNormalizer::normalize(
                    $rawIdentifier,
                    $region
                );
            } catch (\Throwable) {
                $normalizedPhone = '';
            }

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
