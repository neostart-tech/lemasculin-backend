<?php

namespace App\Services\Authentication;

use App\Models\AuthenticationCode;
use App\Models\User;
use App\Support\PhoneNormalizer;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

class AuthenticationCodeService
{
    public function issue(
        User $user,
        string $channel,
        string $purpose,
        string $destination
    ): string {
        $this->assertPersistedUser($user);
        $this->assertChannel($channel);
        $this->assertPurpose($purpose);

        $normalizedDestination = $this->normalizeDestination(
            $channel,
            $destination
        );

        return DB::transaction(
            function () use (
                $user,
                $channel,
                $purpose,
                $normalizedDestination
            ): string {
                $lockedUser = $this->lockUser($user);

                /*
                 * A new code replaces every active code for the same
                 * authentication flow, even when its destination changes.
                 */
                $this->consumeActiveFlow(
                    $lockedUser,
                    $channel,
                    $purpose
                );

                return $this->createCode(
                    $lockedUser,
                    $channel,
                    $purpose,
                    $normalizedDestination,
                    0
                );
            }
        );
    }

    public function resend(
        User $user,
        string $channel,
        string $purpose,
        string $destination
    ): string {
        $this->assertPersistedUser($user);
        $this->assertChannel($channel);
        $this->assertPurpose($purpose);

        $normalizedDestination = $this->normalizeDestination(
            $channel,
            $destination
        );

        return DB::transaction(
            function () use (
                $user,
                $channel,
                $purpose,
                $normalizedDestination
            ): string {
                $lockedUser = $this->lockUser($user);

                /*
                 * Resend is restricted to the current destination.
                 * Changing email or phone starts a new flow through issue(),
                 * which invalidates the previous active code explicitly.
                 */
                $latest = $this->flowQuery(
                    $lockedUser,
                    $channel,
                    $purpose
                )
                    ->latest('id')
                    ->lockForUpdate()
                    ->first();

                if (!$latest) {
                    return $this->createCode(
                        $lockedUser,
                        $channel,
                        $purpose,
                        $normalizedDestination,
                        0
                    );
                }

                if (
                    $latest->destination
                    !== $normalizedDestination
                ) {
                    throw new DomainException(
                        'Authentication code destination cannot change during resend.'
                    );
                }

                if (
                    $latest->isConsumed()
                    || $latest->isExpired()
                ) {
                    $this->consumeActiveFlow(
                        $lockedUser,
                        $channel,
                        $purpose
                    );

                    return $this->createCode(
                        $lockedUser,
                        $channel,
                        $purpose,
                        $normalizedDestination,
                        0
                    );
                }

                $cooldown = max(
                    0,
                    (int) config(
                        'account_verification.resend_cooldown_seconds',
                        60
                    )
                );

                if (
                    $latest->created_at
                    && $latest->created_at
                        ->copy()
                        ->addSeconds($cooldown)
                        ->isFuture()
                ) {
                    throw new DomainException(
                        'Authentication code resend cooldown is active.'
                    );
                }

                $maxResends = max(
                    0,
                    (int) config(
                        'account_verification.max_resends',
                        5
                    )
                );

                if ($latest->resend_count >= $maxResends) {
                    throw new DomainException(
                        'Authentication code resend limit reached.'
                    );
                }

                $nextResendCount = $latest->resend_count + 1;

                $this->consumeActiveFlow(
                    $lockedUser,
                    $channel,
                    $purpose
                );

                return $this->createCode(
                    $lockedUser,
                    $channel,
                    $purpose,
                    $normalizedDestination,
                    $nextResendCount
                );
            }
        );
    }

    /**
     * Start a destination change without letting identical requests bypass
     * resend throttling.
     *
     * A different destination intentionally starts a new flow and consumes
     * the previous one. Repeating the same destination follows the normal
     * resend cooldown and resend-count rules.
     */
    public function issueOrResendForDestination(
        User $user,
        string $channel,
        string $purpose,
        string $destination
    ): string {
        $this->assertPersistedUser($user);
        $this->assertChannel($channel);
        $this->assertPurpose($purpose);

        $normalizedDestination = $this->normalizeDestination(
            $channel,
            $destination
        );

        return DB::transaction(
            function () use (
                $user,
                $channel,
                $purpose,
                $normalizedDestination
            ): string {
                $lockedUser = $this->lockUser($user);

                $latest = $this->flowQuery(
                    $lockedUser,
                    $channel,
                    $purpose
                )
                    ->latest('id')
                    ->lockForUpdate()
                    ->first();

                if (!$latest) {
                    return $this->createCode(
                        $lockedUser,
                        $channel,
                        $purpose,
                        $normalizedDestination,
                        0
                    );
                }

                /*
                 * Choosing another destination is an intentional new change
                 * request. The old code is consumed before the replacement
                 * code is created so only one destination remains active.
                 */
                if (
                    $latest->destination
                    !== $normalizedDestination
                ) {
                    $this->consumeActiveFlow(
                        $lockedUser,
                        $channel,
                        $purpose
                    );

                    return $this->createCode(
                        $lockedUser,
                        $channel,
                        $purpose,
                        $normalizedDestination,
                        0
                    );
                }

                if (
                    $latest->isConsumed()
                    || $latest->isExpired()
                ) {
                    $this->consumeActiveFlow(
                        $lockedUser,
                        $channel,
                        $purpose
                    );

                    return $this->createCode(
                        $lockedUser,
                        $channel,
                        $purpose,
                        $normalizedDestination,
                        0
                    );
                }

                $cooldown = max(
                    0,
                    (int) config(
                        'account_verification.resend_cooldown_seconds',
                        60
                    )
                );

                if (
                    $latest->created_at
                    && $latest->created_at
                        ->copy()
                        ->addSeconds($cooldown)
                        ->isFuture()
                ) {
                    throw new DomainException(
                        'Authentication code resend cooldown is active.'
                    );
                }

                $maxResends = max(
                    0,
                    (int) config(
                        'account_verification.max_resends',
                        5
                    )
                );

                if ($latest->resend_count >= $maxResends) {
                    throw new DomainException(
                        'Authentication code resend limit reached.'
                    );
                }

                $nextResendCount = $latest->resend_count + 1;

                $this->consumeActiveFlow(
                    $lockedUser,
                    $channel,
                    $purpose
                );

                return $this->createCode(
                    $lockedUser,
                    $channel,
                    $purpose,
                    $normalizedDestination,
                    $nextResendCount
                );
            }
        );
    }

    public function verify(
        User $user,
        string $channel,
        string $purpose,
        string $destination,
        string $plainCode
    ): bool {
        $this->assertPersistedUser($user);
        $this->assertChannel($channel);
        $this->assertPurpose($purpose);

        $normalizedDestination = $this->normalizeDestination(
            $channel,
            $destination
        );

        return DB::transaction(
            function () use (
                $user,
                $channel,
                $purpose,
                $normalizedDestination,
                $plainCode
            ): bool {
                $lockedUser = $this->lockUser($user);

                $code = $this->activeQuery(
                    $lockedUser,
                    $channel,
                    $purpose,
                    $normalizedDestination
                )
                    ->latest('id')
                    ->lockForUpdate()
                    ->first();

                if (!$code) {
                    return false;
                }

                if ($code->isExpired()) {
                    $code->forceFill([
                        'consumed_at' => now(),
                    ])->save();

                    return false;
                }

                if ($code->attempts >= $code->max_attempts) {
                    $code->forceFill([
                        'consumed_at' => now(),
                    ])->save();

                    return false;
                }

                if (Hash::check($plainCode, $code->code_hash)) {
                    $code->forceFill([
                        'consumed_at' => now(),
                    ])->save();

                    return true;
                }

                $attempts = $code->attempts + 1;

                $code->forceFill([
                    'attempts' => $attempts,
                    'consumed_at' => $attempts >= $code->max_attempts
                        ? now()
                        : null,
                ])->save();

                return false;
            }
        );
    }

    public function invalidateActiveFlow(
        User $user,
        string $channel,
        string $purpose
    ): void {
        $this->assertPersistedUser($user);
        $this->assertChannel($channel);
        $this->assertPurpose($purpose);

        DB::transaction(
            function () use (
                $user,
                $channel,
                $purpose
            ): void {
                $lockedUser = $this->lockUser($user);

                $this->consumeActiveFlow(
                    $lockedUser,
                    $channel,
                    $purpose
                );
            }
        );
    }

    public function invalidateIssuedCode(
        User $user,
        string $channel,
        string $purpose,
        string $destination,
        string $plainCode
    ): void {
        $this->assertPersistedUser($user);
        $this->assertChannel($channel);
        $this->assertPurpose($purpose);

        $normalizedDestination = $this->normalizeDestination(
            $channel,
            $destination
        );

        DB::transaction(
            function () use (
                $user,
                $channel,
                $purpose,
                $normalizedDestination,
                $plainCode
            ): void {
                $lockedUser = $this->lockUser($user);

                /*
                 * Only the exact code whose delivery failed may be consumed.
                 * A concurrent request may already have issued a newer code.
                 */
                $latest = $this->activeQuery(
                    $lockedUser,
                    $channel,
                    $purpose,
                    $normalizedDestination
                )
                    ->latest('id')
                    ->lockForUpdate()
                    ->first();

                if (
                    !$latest
                    || !Hash::check(
                        $plainCode,
                        $latest->code_hash
                    )
                ) {
                    return;
                }

                $latest->forceFill([
                    'consumed_at' => now(),
                ])->save();
            }
        );
    }

    private function createCode(
        User $user,
        string $channel,
        string $purpose,
        string $normalizedDestination,
        int $resendCount
    ): string {
        $length = (int) config(
            'account_verification.code_length',
            6
        );

        if ($length < 4 || $length > 9) {
            throw new DomainException(
                'Authentication code length must be between 4 and 9.'
            );
        }

        $expiresMinutes = max(
            1,
            (int) config(
                'account_verification.expires_minutes',
                10
            )
        );

        $maxAttempts = max(
            1,
            (int) config(
                'account_verification.max_attempts',
                5
            )
        );

        $plainCode = str_pad(
            (string) random_int(
                0,
                (10 ** $length) - 1
            ),
            $length,
            '0',
            STR_PAD_LEFT
        );

        AuthenticationCode::query()->create([
            'salon_id' => $user->salon_id,
            'user_id' => $user->id,
            'channel' => $channel,
            'purpose' => $purpose,
            'destination' => $normalizedDestination,
            'code_hash' => Hash::make($plainCode),
            'expires_at' => now()->addMinutes(
                $expiresMinutes
            ),
            'attempts' => 0,
            'max_attempts' => $maxAttempts,
            'resend_count' => $resendCount,
            'consumed_at' => null,
        ]);

        return $plainCode;
    }

    private function lockUser(User $user): User
    {
        return User::query()
            ->whereKey($user->getKey())
            ->where('salon_id', $user->salon_id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function consumeActiveFlow(
        User $user,
        string $channel,
        string $purpose
    ): void {
        $this->activeFlowQuery(
            $user,
            $channel,
            $purpose
        )
            ->lockForUpdate()
            ->get()
            ->each(
                static function (
                    AuthenticationCode $code
                ): void {
                    $code->forceFill([
                        'consumed_at' => now(),
                    ])->save();
                }
            );
    }

    private function flowQuery(
        User $user,
        string $channel,
        string $purpose
    ): Builder {
        return AuthenticationCode::query()
            ->where('salon_id', $user->salon_id)
            ->where('user_id', $user->id)
            ->where('channel', $channel)
            ->where('purpose', $purpose);
    }

    private function activeFlowQuery(
        User $user,
        string $channel,
        string $purpose
    ): Builder {
        return $this->flowQuery(
            $user,
            $channel,
            $purpose
        )->whereNull('consumed_at');
    }

    private function activeQuery(
        User $user,
        string $channel,
        string $purpose,
        string $normalizedDestination
    ): Builder {
        return $this->query(
            $user,
            $channel,
            $purpose,
            $normalizedDestination
        )->whereNull('consumed_at');
    }

    private function query(
        User $user,
        string $channel,
        string $purpose,
        string $normalizedDestination
    ): Builder {
        return AuthenticationCode::query()
            ->where('salon_id', $user->salon_id)
            ->where('user_id', $user->id)
            ->where('channel', $channel)
            ->where('purpose', $purpose)
            ->where(
                'destination',
                $normalizedDestination
            );
    }

    private function normalizeDestination(
        string $channel,
        string $destination
    ): string {
        if ($channel === AuthenticationCode::CHANNEL_EMAIL) {
            $normalized = mb_strtolower(
                trim($destination)
            );

            if (
                $normalized === ''
                || filter_var(
                    $normalized,
                    FILTER_VALIDATE_EMAIL
                ) === false
            ) {
                throw new InvalidArgumentException(
                    'Invalid email destination.'
                );
            }

            return $normalized;
        }

        $normalized = PhoneNormalizer::normalize(
            $destination
        );

        if ($normalized === '') {
            throw new InvalidArgumentException(
                'Invalid phone destination.'
            );
        }

        return $normalized;
    }

    private function assertPersistedUser(User $user): void
    {
        if (
            !$user->exists
            || !$user->getKey()
            || !$user->salon_id
        ) {
            throw new InvalidArgumentException(
                'Authentication codes require a persisted salon user.'
            );
        }
    }

    private function assertChannel(string $channel): void
    {
        if (
            !in_array(
                $channel,
                AuthenticationCode::CHANNELS,
                true
            )
        ) {
            throw new InvalidArgumentException(
                'Unsupported authentication code channel.'
            );
        }
    }

    private function assertPurpose(string $purpose): void
    {
        if (
            !in_array(
                $purpose,
                AuthenticationCode::PURPOSES,
                true
            )
        ) {
            throw new InvalidArgumentException(
                'Unsupported authentication code purpose.'
            );
        }
    }
}
