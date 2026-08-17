<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuthenticationCode;
use App\Models\User;
use App\Services\Authentication\AccountIdentityChangeService;
use App\Services\CurrentSalon;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

final class AccountIdentityChangeController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon,
        private readonly AccountIdentityChangeService $identityChange
    ) {
    }

    public function requestChange(
        Request $request
    ) {
        $validated = $request->validate([
            'channel' => [
                'required',
                'string',
                Rule::in([
                    AuthenticationCode::CHANNEL_EMAIL,
                    AuthenticationCode::CHANNEL_WHATSAPP,
                ]),
            ],
            'destination' => [
                'required',
                'string',
                'max:255',
            ],
            'phone_country' => [
                'nullable',
                'string',
                'size:2',
            ],
            'current_password' => [
                'required',
                'string',
            ],
        ]);

        $user = $this->currentUserForSalon(
            $request
        );

        try {
            $this->identityChange->requestChange(
                $user,
                $validated['channel'],
                $validated['destination'],
                $validated['phone_country'] ?? null,
                $validated['current_password']
            );
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (DomainException $exception) {
            return $this->businessFailure(
                $exception
            );
        } catch (Throwable) {
            return response()->json([
                'message' => (
                    'Le code de vérification ne peut pas '
                    .'être envoyé pour le moment.'
                ),
            ], 503);
        }

        return response()->json([
            'message' => 'Code de vérification envoyé.',
        ]);
    }

    public function verify(
        Request $request
    ) {
        $validated = $request->validate([
            'channel' => [
                'required',
                'string',
                Rule::in([
                    AuthenticationCode::CHANNEL_EMAIL,
                    AuthenticationCode::CHANNEL_WHATSAPP,
                ]),
            ],
            'destination' => [
                'required',
                'string',
                'max:255',
            ],
            'phone_country' => [
                'nullable',
                'string',
                'size:2',
            ],
            'code' => [
                'required',
                'string',
                'regex:/^\d{4,9}$/',
            ],
        ]);

        $user = $this->currentUserForSalon(
            $request
        );

        try {
            $verified = $this->identityChange
                ->verifyChange(
                    $user,
                    $validated['channel'],
                    $validated['destination'],
                    $validated['phone_country'] ?? null,
                    $validated['code']
                );
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (DomainException) {
            $verified = false;
        }

        if (!$verified) {
            return response()->json([
                'message' => 'Code expiré ou invalide.',
            ], 400);
        }

        return response()->json([
            'message' => 'Identité de connexion mise à jour.',
        ]);
    }

    private function businessFailure(
        DomainException $exception
    ) {
        return match ($exception->getMessage()) {
            'Authentication code resend cooldown is active.' =>
                response()->json([
                    'message' => (
                        'Veuillez patienter avant de demander '
                        .'un nouveau code.'
                    ),
                ], 429),

            'Authentication code resend limit reached.' =>
                response()->json([
                    'message' => (
                        'Le nombre maximal de renvois a été atteint.'
                    ),
                ], 429),

            default =>
                response()->json([
                    'message' => (
                        'Le changement d’identité ne peut pas '
                        .'être démarré.'
                    ),
                ], 400),
        };
    }

    private function currentUserForSalon(
        Request $request
    ): User {
        $user = $request->user();
        $salon = $this->currentSalon
            ->forRequest($request);

        abort_unless(
            $user
            && (int) $user->salon_id
                === (int) $salon->id,
            404
        );

        return $user;
    }
}
