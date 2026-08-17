<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuthenticationCode;
use App\Models\User;
use App\Services\Authentication\AuthenticationCodeDeliveryService;
use App\Services\Authentication\AuthenticationCodeService;
use App\Services\Authentication\ClientAccountLinker;
use App\Services\CurrentSalon;
use App\Support\PhoneNormalizer;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use libphonenumber\PhoneNumberUtil;
use Throwable;

final class PublicRegistrationVerificationController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon,
        private readonly AuthenticationCodeService $authenticationCodes,
        private readonly AuthenticationCodeDeliveryService $delivery,
        private readonly ClientAccountLinker $clientAccountLinker
    ) {
    }

    public function verify(Request $request)
    {
        $validated = $this->validateIdentityRequest(
            $request,
            true
        );

        $salon = $this->currentSalon->forRequest(
            $request
        );

        [$channel, $destination] = $this->identity(
            $validated
        );

        $user = $this->userByIdentity(
            $salon->id,
            $channel,
            $destination
        );

        if (
            !$user
            || !$user->active
            || $user->role !== 'client'
            || $this->isVerified(
                $user,
                $channel
            )
        ) {
            return $this->invalidCodeResponse();
        }

        $verified = $this->authenticationCodes->verify(
            $user,
            $channel,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $destination,
            $validated['code']
        );

        if (!$verified) {
            return $this->invalidCodeResponse();
        }

        $markedVerified = DB::transaction(
            function () use (
                $user,
                $channel,
                $destination
            ): bool {
                $lockedUser = User::query()
                    ->whereKey($user->id)
                    ->where(
                        'salon_id',
                        $user->salon_id
                    )
                    ->lockForUpdate()
                    ->first();

                if (
                    !$lockedUser
                    || !$lockedUser->active
                    || $lockedUser->role !== 'client'
                    || $this->isVerified(
                        $lockedUser,
                        $channel
                    )
                    || $this->destinationFor(
                        $lockedUser,
                        $channel
                    ) !== $destination
                ) {
                    return false;
                }

                $lockedUser->forceFill([
                    $channel
                    === AuthenticationCode::CHANNEL_EMAIL
                        ? 'email_verified_at'
                        : 'phone_verified_at' => now(),
                ])->save();

                return true;
            }
        );

        if (!$markedVerified) {
            return $this->invalidCodeResponse();
        }

        if (
            $channel
            === AuthenticationCode::CHANNEL_WHATSAPP
        ) {
            /*
             * Phone verification is complete before account linking starts.
             * Linking is intentionally limited to the verified canonical
             * phone and never creates or transfers a Client profile.
             */
            $this->clientAccountLinker
                ->linkVerifiedPhone(
                    $user->fresh()
                );
        }

        return response()->json([
            'message' => 'Identité vérifiée.',
        ]);
    }

    public function resend(Request $request)
    {
        $validated = $this->validateIdentityRequest(
            $request,
            false
        );

        $salon = $this->currentSalon->forRequest(
            $request
        );

        [$channel, $destination] = $this->identity(
            $validated
        );

        $user = $this->userByIdentity(
            $salon->id,
            $channel,
            $destination
        );

        /*
         * The same success response is returned when the identity does not
         * exist, is inactive, is not a public client account, or is already
         * verified. This prevents account enumeration through the resend
         * endpoint.
         */
        if (
            !$user
            || !$user->active
            || $user->role !== 'client'
            || $this->isVerified(
                $user,
                $channel
            )
        ) {
            return $this->resendSuccessResponse();
        }

        try {
            $plainCode = $this->authenticationCodes->resend(
                $user,
                $channel,
                AuthenticationCode::PURPOSE_REGISTRATION,
                $destination
            );
        } catch (DomainException $exception) {
            if (
                $exception->getMessage()
                === 'Authentication code resend cooldown is active.'
            ) {
                return response()->json([
                    'message' => (
                        'Veuillez patienter avant de demander '
                        .'un nouveau code.'
                    ),
                ], 429);
            }

            if (
                $exception->getMessage()
                === 'Authentication code resend limit reached.'
            ) {
                return response()->json([
                    'message' => (
                        'La limite de renvoi de codes '
                        .'a été atteinte.'
                    ),
                ], 429);
            }

            throw $exception;
        }

        try {
            $this->delivery->deliver(
                $user,
                $channel,
                AuthenticationCode::PURPOSE_REGISTRATION,
                $destination,
                $plainCode
            );
        } catch (Throwable) {
            /*
             * A code whose delivery failed must not remain valid. Only the
             * exact code from this request is invalidated so a concurrent,
             * newer successful resend cannot be consumed accidentally.
             */
            $this->authenticationCodes
                ->invalidateIssuedCode(
                    $user,
                    $channel,
                    AuthenticationCode::PURPOSE_REGISTRATION,
                    $destination,
                    $plainCode
                );

            return response()->json([
                'message' => (
                    'Le code de vérification ne peut pas '
                    .'être envoyé pour le moment.'
                ),
            ], 503);
        }

        return $this->resendSuccessResponse();
    }

    private function validateIdentityRequest(
        Request $request,
        bool $requiresCode
    ): array {
        $rules = [
            'channel' => [
                'required',
                'string',
                Rule::in([
                    AuthenticationCode::CHANNEL_EMAIL,
                    AuthenticationCode::CHANNEL_WHATSAPP,
                ]),
            ],
            'email' => [
                'nullable',
                'email',
                'max:255',
                'required_if:channel,email',
            ],
            'phone' => [
                'nullable',
                'string',
                'max:64',
                'required_if:channel,whatsapp',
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
        ];

        if ($requiresCode) {
            $rules['code'] = [
                'required',
                'string',
                'regex:/^\d{4,9}$/',
            ];
        }

        return $request->validate($rules);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function identity(
        array $validated
    ): array {
        $channel = $validated['channel'];

        if (
            $channel
            === AuthenticationCode::CHANNEL_EMAIL
        ) {
            return [
                $channel,
                mb_strtolower(
                    trim($validated['email'])
                ),
            ];
        }

        $phone = trim(
            $validated['phone']
        );

        $region = isset(
            $validated['phone_country']
        )
            ? strtoupper(
                trim(
                    $validated['phone_country']
                )
            )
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

        return [
            $channel,
            $normalized,
        ];
    }

    private function userByIdentity(
        int $salonId,
        string $channel,
        string $destination
    ): ?User {
        $column = $channel
        === AuthenticationCode::CHANNEL_EMAIL
            ? 'email_normalized'
            : 'phone_normalized';

        return User::query()
            ->where('salon_id', $salonId)
            ->where(
                $column,
                $destination
            )
            ->first();
    }

    private function destinationFor(
        User $user,
        string $channel
    ): string {
        return trim(
            (string) (
                $channel
                === AuthenticationCode::CHANNEL_EMAIL
                    ? $user->email_normalized
                    : $user->phone_normalized
            )
        );
    }

    private function isVerified(
        User $user,
        string $channel
    ): bool {
        return $channel
        === AuthenticationCode::CHANNEL_EMAIL
            ? $user->email_verified_at !== null
            : $user->phone_verified_at !== null;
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

    private function invalidCodeResponse()
    {
        return response()->json([
            'message' => 'Code expiré ou invalide.',
        ], 400);
    }

    private function resendSuccessResponse()
    {
        return response()->json([
            'message' => (
                'Un nouveau code de vérification '
                .'a été envoyé.'
            ),
        ]);
    }
}
