<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
return new class extends Migration
{
    private const SALON_SLUG = 'sab-esthetic';

    private const LEGACY_REGION = 'TG';

    private const EXPECTED_COUNTRY_PREFIX = '+228';

    public function up(): void
    {
        DB::transaction(function (): void {
            $salon = DB::table('salons')
                ->where('slug', self::SALON_SLUG)
                ->lockForUpdate()
                ->first(['id']);

            /*
             * This is a one-time historical data transition. Fresh
             * installations may not have Sab Esthetic seeded while the
             * migration stack is running, so there is nothing to migrate.
             */
            if ($salon === null) {
                return;
            }

            $legacyUsers = DB::table('users')
                ->where('salon_id', $salon->id)
                ->whereNotNull('phone_normalized')
                ->where('phone_normalized', 'not like', '+%')
                ->orderBy('id')
                ->lockForUpdate()
                ->get([
                    'id',
                    'phone',
                    'phone_normalized',
                    'phone_verified_at',
                ]);

            $phoneUtil = PhoneNumberUtil::getInstance();

            foreach ($legacyUsers as $user) {
                $this->migrateUser(
                    (int) $salon->id,
                    $user,
                    $phoneUtil
                );
            }
        });
    }

    public function down(): void
    {
        /*
         * E.164 is a safer and unambiguous canonical representation.
         * Reintroducing a national number during rollback would lose the
         * explicit country context, so this data migration is intentionally
         * non-destructive.
         */
    }

    private function migrateUser(
        int $salonId,
        object $user,
        PhoneNumberUtil $phoneUtil
    ): void {
        if ($user->phone_verified_at !== null) {
            throw new \RuntimeException(
                "Refusing to rewrite verified legacy phone identity "
                ."for user [{$user->id}]."
            );
        }

        $normalizedE164 = $this->legacyTogoleseToE164(
            (string) $user->phone_normalized,
            (int) $user->id,
            $phoneUtil
        );

        $rawE164 = $this->legacyTogoleseToE164(
            (string) $user->phone,
            (int) $user->id,
            $phoneUtil
        );

        if ($rawE164 !== $normalizedE164) {
            throw new \RuntimeException(
                "Legacy user phone representations disagree "
                ."for user [{$user->id}]."
            );
        }

        $clients = DB::table('clients')
            ->where('salon_id', $salonId)
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get([
                'id',
                'phone',
            ]);

        if ($clients->count() !== 1) {
            throw new \RuntimeException(
                "Expected exactly one linked client for legacy "
                ."phone identity user [{$user->id}]."
            );
        }

        $client = $clients->first();

        $clientE164 = $this->legacyTogoleseToE164(
            (string) $client->phone,
            (int) $user->id,
            $phoneUtil
        );

        if ($clientE164 !== $normalizedE164) {
            throw new \RuntimeException(
                "Linked client phone does not match legacy "
                ."user identity [{$user->id}]."
            );
        }

        $this->assertNoUserCollision(
            $salonId,
            (int) $user->id,
            $normalizedE164,
            $phoneUtil
        );

        $this->assertNoClientCollision(
            $salonId,
            (int) $client->id,
            $normalizedE164,
            $phoneUtil
        );

        DB::table('users')
            ->where('id', $user->id)
            ->where('salon_id', $salonId)
            ->update([
                'phone' => $normalizedE164,
                'phone_normalized' => $normalizedE164,
                'updated_at' => now(),
            ]);

        DB::table('clients')
            ->where('id', $client->id)
            ->where('salon_id', $salonId)
            ->update([
                'phone' => $normalizedE164,
                'updated_at' => now(),
            ]);
    }

    private function legacyTogoleseToE164(
        string $value,
        int $userId,
        PhoneNumberUtil $phoneUtil
    ): string {
        $value = trim($value);

        if ($value === '') {
            throw new \RuntimeException(
                "Empty legacy phone identity for user [{$userId}]."
            );
        }

        try {
            $parsed = $phoneUtil->parse(
                $value,
                self::LEGACY_REGION
            );
        } catch (NumberParseException $exception) {
            throw new \RuntimeException(
                "Unparseable legacy phone identity "
                ."for user [{$userId}].",
                previous: $exception
            );
        }

        if (
            !$phoneUtil->isValidNumberForRegion(
                $parsed,
                self::LEGACY_REGION
            )
        ) {
            throw new \RuntimeException(
                "Legacy phone identity is not valid for TG "
                ."for user [{$userId}]."
            );
        }

        $e164 = $phoneUtil->format(
            $parsed,
            PhoneNumberFormat::E164
        );

        if (
            !str_starts_with(
                $e164,
                self::EXPECTED_COUNTRY_PREFIX
            )
        ) {
            throw new \RuntimeException(
                "Legacy phone identity resolved outside TG "
                ."for user [{$userId}]."
            );
        }

        return $e164;
    }

    private function assertNoUserCollision(
        int $salonId,
        int $userId,
        string $targetE164,
        PhoneNumberUtil $phoneUtil
    ): void {
        $others = DB::table('users')
            ->where('salon_id', $salonId)
            ->where('id', '!=', $userId)
            ->whereNotNull('phone_normalized')
            ->lockForUpdate()
            ->get([
                'id',
                'phone_normalized',
            ]);

        foreach ($others as $other) {
            if (
                $this->equivalentE164(
                    (string) $other->phone_normalized,
                    $phoneUtil
                ) === $targetE164
            ) {
                throw new \RuntimeException(
                    "Phone identity collision detected in salon "
                    ."for user [{$userId}]."
                );
            }
        }
    }

    private function assertNoClientCollision(
        int $salonId,
        int $clientId,
        string $targetE164,
        PhoneNumberUtil $phoneUtil
    ): void {
        $others = DB::table('clients')
            ->where('salon_id', $salonId)
            ->where('id', '!=', $clientId)
            ->whereNotNull('phone')
            ->lockForUpdate()
            ->get([
                'id',
                'phone',
            ]);

        foreach ($others as $other) {
            if (
                $this->equivalentE164(
                    (string) $other->phone,
                    $phoneUtil
                ) === $targetE164
            ) {
                throw new \RuntimeException(
                    "Client phone collision detected in salon "
                    ."for client [{$clientId}]."
                );
            }
        }
    }

    private function equivalentE164(
        string $value,
        PhoneNumberUtil $phoneUtil
    ): ?string {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        try {
            $parsed = $phoneUtil->parse(
                $value,
                self::LEGACY_REGION
            );
        } catch (NumberParseException) {
            return null;
        }

        if (!$phoneUtil->isValidNumber($parsed)) {
            return null;
        }

        return $phoneUtil->format(
            $parsed,
            PhoneNumberFormat::E164
        );
    }
};
