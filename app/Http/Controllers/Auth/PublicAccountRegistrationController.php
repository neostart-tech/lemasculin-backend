<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuthenticationCode;
use App\Models\User;
use App\Services\Authentication\AuthenticationCodeDeliveryService;
use App\Services\Authentication\AuthenticationCodeService;
use App\Services\CurrentSalon;
use App\Support\PhoneNormalizer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use libphonenumber\PhoneNumberUtil;
use Throwable;

final class PublicAccountRegistrationController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon,
        private readonly AuthenticationCodeService $authenticationCodes,
        private readonly AuthenticationCodeDeliveryService $delivery
    ) {
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
            ],
            'email' => [
                'nullable',
                'email',
                'max:255',
            ],
            'phone' => [
                'nullable',
                'string',
                'max:64',
            ],
            'phone_country' => [
                'nullable',
                'string',
                'size:2',
                function (
                    string $attribute,
                    mixed $value,
                    \Closure $fail
                ): void {
                    if (!$this->isSupportedPhoneRegion($value)) {
                        $fail(
                            'Le pays du numéro de téléphone est invalide.'
                        );
                    }
                },
            ],
            'password' => [
                'required',
                'string',
                'min:8',
                'confirmed',
            ],
        ]);

        $salon = $this->currentSalon->forRequest($request);

        $email = $this->normalizeEmail(
            $validated['email'] ?? null
        );

        $phone = $this->normalizePhoneInput(
            $validated['phone'] ?? null,
            $validated['phone_country'] ?? null,
            array_key_exists(
                'phone_country',
                $validated
            )
        );

        $this->assertIdentityPresent(
            $email,
            $phone
        );

        $this->assertIdentityUnique(
            $salon->id,
            $email,
            $phone
        );

        try {
            $user = User::query()->create([
                'salon_id' => $salon->id,
                'name' => trim($validated['name']),
                'email' => $email,
                'phone' => $phone,
                'password' => Hash::make(
                    $validated['password']
                ),
                'role' => 'client',
                'active' => true,
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            /*
             * The database remains the final concurrency guard. Re-run the
             * scoped checks so a race produces the same validation contract
             * as the normal preflight path.
             */
            $this->assertIdentityUnique(
                $salon->id,
                $email,
                $phone
            );

            throw $exception;
        }

        $requiredChannels = [];

        try {
            if ($email !== null) {
                $this->issueAndDeliver(
                    $user,
                    AuthenticationCode::CHANNEL_EMAIL,
                    $email
                );

                $requiredChannels[] =
                    AuthenticationCode::CHANNEL_EMAIL;
            }

            if ($phone !== null) {
                $this->issueAndDeliver(
                    $user,
                    AuthenticationCode::CHANNEL_WHATSAPP,
                    $phone
                );

                $requiredChannels[] =
                    AuthenticationCode::CHANNEL_WHATSAPP;
            }
        } catch (Throwable) {
            /*
             * A partially delivered registration must not leave an orphaned
             * account that cannot be registered again. Deleting the user
             * cascades every registration code. A message already accepted
             * by a provider may arrive, but its code is then unusable.
             */
            $user->delete();

            return response()->json([
                'message' => (
                    'Le compte ne peut pas être créé '
                    .'pour le moment.'
                ),
            ], 503);
        }

        return response()->json([
            'message' => (
                'Compte créé. Vérifiez votre identité '
                .'pour continuer.'
            ),
            'verification_required' => $requiredChannels,
        ], 201);
    }

    private function issueAndDeliver(
        User $user,
        string $channel,
        string $destination
    ): void {
        $plainCode = $this->authenticationCodes->issue(
            $user,
            $channel,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $destination
        );

        try {
            $this->delivery->deliver(
                $user,
                $channel,
                AuthenticationCode::PURPOSE_REGISTRATION,
                $destination,
                $plainCode
            );
        } catch (Throwable $exception) {
            $this->authenticationCodes->invalidateIssuedCode(
                $user,
                $channel,
                AuthenticationCode::PURPOSE_REGISTRATION,
                $destination,
                $plainCode
            );

            throw $exception;
        }
    }

    private function normalizeEmail(
        mixed $email
    ): ?string {
        if (!is_string($email)) {
            return null;
        }

        $normalized = mb_strtolower(
            trim($email)
        );

        return $normalized === ''
            ? null
            : $normalized;
    }

    private function normalizePhoneInput(
        mixed $phone,
        mixed $phoneCountry,
        bool $phoneCountryWasProvided
    ): ?string {
        if ($phone === null) {
            if ($phoneCountryWasProvided) {
                throw ValidationException::withMessages([
                    'phone_country' => [
                        'Le pays du téléphone nécessite un numéro.',
                    ],
                ]);
            }

            return null;
        }

        if (!is_string($phone)) {
            throw ValidationException::withMessages([
                'phone' => [
                    'Le numéro de téléphone est invalide.',
                ],
            ]);
        }

        $phone = trim($phone);

        if ($phone === '') {
            if ($phoneCountryWasProvided) {
                throw ValidationException::withMessages([
                    'phone_country' => [
                        'Le pays du téléphone nécessite un numéro.',
                    ],
                ]);
            }

            return null;
        }

        $region = is_string($phoneCountry)
            ? strtoupper(trim($phoneCountry))
            : null;

        try {
            $normalized = PhoneNormalizer::normalize(
                $phone,
                $region
            );
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'phone' => [
                    'Le numéro de téléphone est invalide.',
                ],
            ]);
        }

        if ($normalized === '') {
            throw ValidationException::withMessages([
                'phone' => [
                    'Le numéro de téléphone est invalide.',
                ],
            ]);
        }

        return $normalized;
    }

    private function isSupportedPhoneRegion(
        mixed $region
    ): bool {
        if (!is_string($region)) {
            return false;
        }

        $normalized = strtoupper(
            trim($region)
        );

        return in_array(
            $normalized,
            PhoneNumberUtil::getInstance()
                ->getSupportedRegions(),
            true
        );
    }

    private function assertIdentityPresent(
        ?string $email,
        ?string $phone
    ): void {
        if ($email !== null || $phone !== null) {
            return;
        }

        throw ValidationException::withMessages([
            'identity' => [
                'Une adresse email ou un numéro de téléphone est requis.',
            ],
        ]);
    }

    private function assertIdentityUnique(
        int $salonId,
        ?string $email,
        ?string $phone
    ): void {
        if (
            $email !== null
            && User::query()
                ->where('salon_id', $salonId)
                ->where(
                    'email_normalized',
                    $email
                )
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'email' => [
                    'Cette adresse email est déjà utilisée.',
                ],
            ]);
        }

        if (
            $phone !== null
            && User::query()
                ->where('salon_id', $salonId)
                ->where(
                    'phone_normalized',
                    $phone
                )
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'phone' => [
                    'Ce numéro de téléphone est déjà utilisé.',
                ],
            ]);
        }
    }
}
