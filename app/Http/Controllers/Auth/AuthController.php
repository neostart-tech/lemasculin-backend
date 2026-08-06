<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\User;
use App\Services\CurrentSalon;
use App\Support\PhoneNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon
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

        $user = filter_var($identifier, FILTER_VALIDATE_EMAIL)
            ? $this->userByEmail($salon->id, $identifier)
            : $this->userByClientPhone($salon->id, $identifier);

        if (
            !$user
            || !$user->active
            || !Hash::check($validated['password'], $user->password)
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
            'email' => ['required', 'email', 'max:255'],
        ]);

        $salon = $this->currentSalon->forRequest($request);
        $email = mb_strtolower(trim($validated['email']));

        $user = $this->userByEmail($salon->id, $email);

        if ($user) {
            $plainToken = Str::random(64);

            DB::table('password_reset_tokens')->updateOrInsert(
                [
                    'salon_id' => $salon->id,
                    'email' => $email,
                ],
                [
                    'token' => Hash::make($plainToken),
                    'created_at' => now(),
                ]
            );

            /*
             * The plain token intentionally remains only in memory.
             * A later outbox implementation will deliver it through an
             * approved WhatsApp/SMS provider after the database operation.
             */
        }

        return response()->json([
            'message' => (
                'Si un compte correspond à cette adresse, '
                .'des instructions ont été envoyées.'
            ),
        ]);
    }

    /**
     * Reset a password with tenant scoping, expiry and one-time consumption.
     */
    public function resetPassword(Request $request)
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'token' => ['required', 'string'],
            'password' => [
                'required',
                'string',
                'min:8',
                'confirmed',
            ],
        ]);

        $salon = $this->currentSalon->forRequest($request);
        $email = mb_strtolower(trim($validated['email']));

        return DB::transaction(function () use (
            $salon,
            $email,
            $validated
        ) {
            $record = DB::table('password_reset_tokens')
                ->where('salon_id', $salon->id)
                ->where('email', $email)
                ->lockForUpdate()
                ->first();

            $expiryMinutes = (int) config(
                'auth.passwords.users.expire',
                60
            );

            $expired = !$record
                || !$record->created_at
                || Carbon::parse($record->created_at)
                    ->addMinutes($expiryMinutes)
                    ->isPast();

            if (
                $expired
                || !Hash::check(
                    $validated['token'],
                    (string) ($record->token ?? '')
                )
            ) {
                return response()->json([
                    'message' => 'Lien expiré ou invalide.',
                ], 400);
            }

            $user = User::query()
                ->where('salon_id', $salon->id)
                ->whereRaw('LOWER(email) = ?', [$email])
                ->lockForUpdate()
                ->first();

            if (!$user) {
                DB::table('password_reset_tokens')
                    ->where('salon_id', $salon->id)
                    ->where('email', $email)
                    ->delete();

                return response()->json([
                    'message' => 'Lien expiré ou invalide.',
                ], 400);
            }

            $user->password = Hash::make(
                $validated['password']
            );
            $user->save();

            /*
             * A password change invalidates every existing device session.
             */
            $user->tokens()->delete();

            DB::table('password_reset_tokens')
                ->where('salon_id', $salon->id)
                ->where('email', $email)
                ->delete();

            return response()->json([
                'message' => (
                    'Mot de passe mis à jour avec succès !'
                ),
            ]);
        });
    }

    private function userByEmail(
        int $salonId,
        string $email
    ): ?User {
        return User::query()
            ->where('salon_id', $salonId)
            ->whereRaw(
                'LOWER(email) = ?',
                [mb_strtolower(trim($email))]
            )
            ->first();
    }

    private function userByClientPhone(
        int $salonId,
        string $phone
    ): ?User {
        $normalizedPhone = PhoneNormalizer::normalize($phone);

        if ($normalizedPhone === '') {
            return null;
        }

        /*
         * This compatibility lookup is intentionally scoped to one salon.
         * A dedicated users.phone_normalized column will replace the
         * collection scan in the next phase.
         */
        $client = Client::query()
            ->where('salon_id', $salonId)
            ->whereNotNull('user_id')
            ->get(['user_id', 'phone'])
            ->first(
                static fn (Client $candidate): bool =>
                    PhoneNormalizer::normalize(
                        $candidate->phone
                    ) === $normalizedPhone
            );

        if (!$client) {
            return null;
        }

        return User::query()
            ->where('salon_id', $salonId)
            ->whereKey($client->user_id)
            ->first();
    }
}
