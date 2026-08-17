<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuthenticationCode;
use App\Models\User;
use App\Services\Authentication\AuthenticationCodeDeliveryService;
use App\Services\Authentication\AuthenticationCodeService;
use App\Services\CurrentSalon;
use App\Support\PhoneNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon,
        private readonly AuthenticationCodeService $authenticationCodes,
        private readonly AuthenticationCodeDeliveryService $authenticationCodeDelivery
    ) {
    }

    /**
     * Authenticate a user and return a Sanctum token.
     *
     * The historical "email" request key is preserved for frontend
     * compatibility. It may contain either an email address or a phone number.
     */
    public function login(Request $request)
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:255'],
        ]);

        $salon = $this->currentSalon->forRequest($request);
        $identifier = trim($validated['email']);
        $isEmailIdentifier = filter_var(
            $identifier,
            FILTER_VALIDATE_EMAIL
        ) !== false;

        $user = $isEmailIdentifier
            ? $this->userByEmail($salon->id, $identifier)
            : $this->userByPhone($salon->id, $identifier);

        $identityVerified = $user
            ? (
                $isEmailIdentifier
                    ? $user->email_verified_at !== null
                    : $user->phone_verified_at !== null
            )
            : false;

        if (
            !$user
            || !$user->active
            || !Hash::check($validated['password'], $user->password)
            || !$identityVerified
        ) {
            throw ValidationException::withMessages([
                'email' => ['Identifiants incorrects.'],
            ]);
        }

        return response()->json([
            'token' => $user
                ->createToken($validated['device_name'])
                ->plainTextToken,
            'user' => $user,
        ]);
    }

    public function me(Request $request)
    {
        return response()->json($request->user());
    }

    public function logout(Request $request)
    {
        $request->user()
            ?->currentAccessToken()
            ?->delete();

        return response()->json([
            'message' => 'Déconnexion réussie.',
        ]);
    }

    /**
     * Prepare a password reset without exposing whether the account exists.
     *
     * Delivery of the reset secret will be connected to the notification
     * outbox in the next authentication phase. The secret is deliberately
     * absent from both the response and application logs.
     */
    public function forgotPassword(Request $request)
    {
        $validated = $request->validate([
            /*
             * The historical "email" key remains the recovery identifier for
             * frontend compatibility. It may now contain either an email
             * address or a phone number.
             */
            'email' => ['required', 'string', 'max:255'],
            'phone_country' => [
                'nullable',
                'string',
                'size:2',
            ],
        ]);

        $salon = $this->currentSalon->forRequest($request);

        $identity = $this->passwordRecoveryIdentity(
            $validated['email'],
            $validated['phone_country'] ?? null
        );

        $user = User::query()
            ->where('salon_id', $salon->id)
            ->where(
                $identity['column'],
                $identity['destination']
            )
            ->first();

        /*
         * Password recovery is available only through the exact verified
         * identity requested on an active account. User remains the only
         * authentication identity source; Client is never consulted here.
         * Every non-eligible account receives the same public response.
         */
        if (
            $user
            && $user->active
            && $user->getAttribute(
                $identity['verified_column']
            ) !== null
        ) {
            $plainCode = $this->authenticationCodes->issue(
                $user,
                $identity['channel'],
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                $identity['destination']
            );

            try {
                /*
                 * Authentication OTPs are delivered synchronously so the
                 * plain code is never serialized into the database queue.
                 */
                $this->authenticationCodeDelivery->deliver(
                    $user,
                    $identity['channel'],
                    AuthenticationCode::PURPOSE_PASSWORD_RESET,
                    $identity['destination'],
                    $plainCode
                );
            } catch (\Throwable) {
                /*
                 * A code that was not delivered must never remain usable.
                 * Invalidate only the exact issued code so a concurrent,
                 * newer successful recovery request is not cancelled.
                 */
                $this->authenticationCodes->invalidateIssuedCode(
                    $user,
                    $identity['channel'],
                    AuthenticationCode::PURPOSE_PASSWORD_RESET,
                    $identity['destination'],
                    $plainCode
                );
            }
        }

        return response()->json([
            'message' => (
                'Si un compte correspond à cette adresse, '
                .'des instructions ont été envoyées.'
            ),
        ]);
    }

    public function resetPassword(Request $request)
    {
        $validated = $request->validate([
            /*
             * The historical "email" key remains the recovery identifier for
             * frontend compatibility. It may contain email or phone.
             */
            'email' => ['required', 'string', 'max:255'],
            'phone_country' => [
                'nullable',
                'string',
                'size:2',
            ],
            /*
             * The historical request key is kept for frontend compatibility.
             * Its value is now the numeric one-time authentication code.
             */
            'token' => [
                'required',
                'string',
                'regex:/^\d{4,9}$/',
            ],
            'password' => [
                'required',
                'string',
                'min:8',
                'confirmed',
            ],
        ]);

        $salon = $this->currentSalon->forRequest($request);

        $identity = $this->passwordRecoveryIdentity(
            $validated['email'],
            $validated['phone_country'] ?? null
        );

        return DB::transaction(function () use (
            $salon,
            $identity,
            $validated
        ) {
            $user = User::query()
                ->where('salon_id', $salon->id)
                ->where(
                    $identity['column'],
                    $identity['destination']
                )
                ->lockForUpdate()
                ->first();

            if (
                !$user
                || !$user->active
                || $user->getAttribute(
                    $identity['verified_column']
                ) === null
            ) {
                if ($user) {
                    $this->authenticationCodes
                        ->invalidateActiveFlow(
                            $user,
                            $identity['channel'],
                            AuthenticationCode::PURPOSE_PASSWORD_RESET
                        );
                }

                return response()->json([
                    'message' => 'Code expiré ou invalide.',
                ], 400);
            }

            /*
             * AuthenticationCodeService performs expiry, attempt limits,
             * tenant and channel scoping, and one-time consumption while
             * holding the authentication flow locks. The outer transaction
             * keeps successful verification atomic with the password update.
             */
            $verified = $this->authenticationCodes->verify(
                $user,
                $identity['channel'],
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                $identity['destination'],
                $validated['token']
            );

            if (!$verified) {
                return response()->json([
                    'message' => 'Code expiré ou invalide.',
                ], 400);
            }

            /*
             * A successful password reset closes every remaining recovery
             * flow for this user, regardless of which verified channel was
             * used. Otherwise an OTP issued on the other channel could still
             * be replayed immediately after the password has changed.
             */
            foreach ([
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::CHANNEL_WHATSAPP,
            ] as $recoveryChannel) {
                $this->authenticationCodes
                    ->invalidateActiveFlow(
                        $user,
                        $recoveryChannel,
                        AuthenticationCode::PURPOSE_PASSWORD_RESET
                    );
            }

            $user->password = Hash::make(
                $validated['password']
            );
            $user->save();

            /*
             * A successful password reset invalidates every existing device
             * session for this user, regardless of the recovery channel.
             */
            $user->tokens()->delete();

            return response()->json([
                'message' => (
                    'Mot de passe mis à jour avec succès !'
                ),
            ]);
        });
    }

    /**
     * Resolve the public recovery identifier without querying Client.
     *
     * @return array{
     *     channel: string,
     *     destination: string,
     *     column: string,
     *     verified_column: string
     * }
     */
    private function passwordRecoveryIdentity(
        string $identifier,
        ?string $phoneCountry
    ): array {
        $identifier = trim($identifier);

        if (
            filter_var(
                $identifier,
                FILTER_VALIDATE_EMAIL
            ) !== false
        ) {
            return [
                'channel' => AuthenticationCode::CHANNEL_EMAIL,
                'destination' => mb_strtolower($identifier),
                'column' => 'email_normalized',
                'verified_column' => 'email_verified_at',
            ];
        }

        $region = $phoneCountry !== null
            ? strtoupper(trim($phoneCountry))
            : null;

        try {
            $phone = PhoneNormalizer::normalize(
                $identifier,
                $region
            );
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'email' => [
                    'L’identifiant de récupération est invalide.',
                ],
            ]);
        }

        if ($phone === '') {
            throw ValidationException::withMessages([
                'email' => [
                    'L’identifiant de récupération est invalide.',
                ],
            ]);
        }

        return [
            'channel' => AuthenticationCode::CHANNEL_WHATSAPP,
            'destination' => $phone,
            'column' => 'phone_normalized',
            'verified_column' => 'phone_verified_at',
        ];
    }

    private function userByEmail(
        int $salonId,
        string $email
    ): ?User {
        $normalizedEmail = mb_strtolower(
            trim($email)
        );

        if ($normalizedEmail === '') {
            return null;
        }

        return User::query()
            ->where('salon_id', $salonId)
            ->where(
                'email_normalized',
                $normalizedEmail
            )
            ->first();
    }

    private function userByPhone(
        int $salonId,
        string $phone
    ): ?User {
        $normalizedPhone = PhoneNormalizer::normalize(
            $phone
        );

        if ($normalizedPhone === '') {
            return null;
        }

        /*
         * User is now the authentication identity source.
         * Client remains a business profile and must not influence
         * credential resolution.
         */
        return User::query()
            ->where('salon_id', $salonId)
            ->where(
                'phone_normalized',
                $normalizedPhone
            )
            ->first();
    }
}
