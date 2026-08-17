<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Authentication\PhoneIdentityVerificationService;
use App\Services\CurrentSalon;
use DomainException;
use Illuminate\Http\Request;
use Throwable;

final class PhoneIdentityVerificationController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon,
        private readonly PhoneIdentityVerificationService $phoneVerification
    ) {
    }

    public function requestCode(Request $request)
    {
        $user = $this->currentUserForSalon($request);

        try {
            /*
             * resend() handles both the first request and later requests.
             * When no flow exists it creates the initial code; otherwise
             * cooldown and resend limits are enforced.
             */
            $this->phoneVerification->resend($user);
        } catch (DomainException $exception) {
            return $this->businessFailure($exception);
        } catch (Throwable) {
            return $this->deliveryUnavailable();
        }

        return response()->json([
            'message' => 'Code de vérification envoyé.',
        ]);
    }

    public function resend(Request $request)
    {
        $user = $this->currentUserForSalon($request);

        try {
            $this->phoneVerification->resend($user);
        } catch (DomainException $exception) {
            return $this->businessFailure($exception);
        } catch (Throwable) {
            return $this->deliveryUnavailable();
        }

        return response()->json([
            'message' => 'Nouveau code de vérification envoyé.',
        ]);
    }

    public function verify(Request $request)
    {
        $validated = $request->validate([
            'code' => [
                'required',
                'string',
                'regex:/^\d{4,9}$/',
            ],
        ]);

        $user = $this->currentUserForSalon($request);

        try {
            $verified = $this->phoneVerification->verify(
                $user,
                $validated['code']
            );
        } catch (DomainException) {
            $verified = false;
        }

        if (!$verified) {
            return response()->json([
                'message' => 'Code expiré ou invalide.',
            ], 400);
        }

        return response()->json([
            'message' => 'Numéro de téléphone vérifié.',
        ]);
    }

    private function currentUserForSalon(Request $request)
    {
        $user = $request->user();
        $salon = $this->currentSalon->forRequest($request);

        abort_unless(
            $user
            && (int) $user->salon_id === (int) $salon->id,
            404
        );

        return $user;
    }

    private function businessFailure(DomainException $exception)
    {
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

            'Phone identity is already verified.' =>
                response()->json([
                    'message' => 'Le numéro de téléphone est déjà vérifié.',
                ], 409),

            'Phone identity is not configured.' =>
                response()->json([
                    'message' => (
                        'Aucun numéro de téléphone ne peut être vérifié.'
                    ),
                ], 422),

            default =>
                response()->json([
                    'message' => (
                        'La vérification du numéro de téléphone '
                        .'ne peut pas être effectuée.'
                    ),
                ], 400),
        };
    }

    private function deliveryUnavailable()
    {
        return response()->json([
            'message' => (
                'Le code de vérification ne peut pas '
                .'être envoyé pour le moment.'
            ),
        ], 503);
    }
}
