<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (
            !Schema::hasColumn('users', 'email_normalized')
            || !Schema::hasColumn('users', 'email_verified_at')
        ) {
            throw new RuntimeException(
                'User email identity columns are required before legacy verification.'
            );
        }

        /*
         * Compatibility transition for accounts created before verified
         * identities existed in this application.
         *
         * Only rows already present when this migration runs are affected.
         * Future users remain unverified until the normal OTP flow succeeds.
         *
         * Phone identities are intentionally untouched because the phone
         * values were backfilled from Client business profiles and do not
         * prove current ownership of the phone number.
         */
        DB::table('users')
            ->whereNotNull('email_normalized')
            ->where('email_normalized', '!=', '')
            ->whereNull('email_verified_at')
            ->update([
                'email_verified_at' => now(),
            ]);
    }

    public function down(): void
    {
        /*
         * Intentionally non-destructive.
         *
         * Once this migration has run, email_verified_at cannot safely tell
         * whether an identity was grandfathered here or verified later by an
         * OTP. Clearing verification timestamps during rollback could lock
         * legitimate users out of their accounts.
         */
    }
};
