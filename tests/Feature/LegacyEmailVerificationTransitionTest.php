<?php

namespace Tests\Feature;

use App\Models\Salon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LegacyEmailVerificationTransitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_transition_verifies_existing_email_identity_only(): void
    {
        $user = $this->user([
            'email' => 'legacy-email@example.test',
            'phone' => '+22890112233',
            'email_verified_at' => null,
            'phone_verified_at' => null,
        ]);

        $this->runTransition();

        $user->refresh();

        $this->assertNotNull(
            $user->email_verified_at
        );

        $this->assertNull(
            $user->phone_verified_at
        );
    }

    public function test_transition_does_not_verify_phone_only_identity(): void
    {
        $user = $this->user([
            'email' => null,
            'phone' => '+22890112234',
            'email_verified_at' => null,
            'phone_verified_at' => null,
        ]);

        $this->runTransition();

        $user->refresh();

        $this->assertNull(
            $user->email_verified_at
        );

        $this->assertNull(
            $user->phone_verified_at
        );
    }

    public function test_transition_preserves_existing_verification_timestamp(): void
    {
        $user = $this->user([
            'email' => 'already-verified@example.test',
            'phone' => null,
        ]);

        /*
         * Verification timestamps are deliberately not mass assignable on
         * User. Seed this historical state explicitly so the test verifies
         * preservation of a real persisted verification timestamp.
         */
        $user->forceFill([
            'email_verified_at' => now()
                ->subDays(10)
                ->startOfSecond(),
        ])->save();

        /*
         * Compare the database-normalized value before and after the
         * transition. This tests preservation rather than PHP/MySQL
         * timestamp representation details.
         */
        $before = $user
            ->fresh()
            ->email_verified_at;

        $this->assertNotNull($before);

        $this->runTransition();

        $after = $user
            ->fresh()
            ->email_verified_at;

        $this->assertNotNull($after);

        $this->assertTrue(
            $after->equalTo($before)
        );
    }

    public function test_transition_is_idempotent(): void
    {
        $user = $this->user([
            'email' => 'idempotent-legacy@example.test',
            'phone' => null,
            'email_verified_at' => null,
        ]);

        $this->runTransition();

        $firstVerifiedAt = $user
            ->fresh()
            ->email_verified_at;

        $this->travel(2)->seconds();

        $this->runTransition();

        $secondVerifiedAt = $user
            ->fresh()
            ->email_verified_at;

        $this->assertTrue(
            $secondVerifiedAt->equalTo($firstVerifiedAt)
        );
    }

    public function test_down_does_not_remove_valid_verification(): void
    {
        $user = $this->user([
            'email' => 'rollback-safe@example.test',
            'phone' => null,
            'email_verified_at' => null,
        ]);

        $migration = $this->transitionMigration();

        $migration->up();

        $verifiedAt = $user
            ->fresh()
            ->email_verified_at;

        $this->assertNotNull($verifiedAt);

        $migration->down();

        $this->assertTrue(
            $user->fresh()
                ->email_verified_at
                ->equalTo($verifiedAt)
        );
    }

    private function runTransition(): void
    {
        $this->transitionMigration()->up();
    }

    private function transitionMigration(): object
    {
        return require database_path(
            'migrations/'
            .'2026_08_10_121500_'
            .'grandfather_legacy_email_verification.php'
        );
    }

    private function user(array $attributes): User
    {
        $salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        return User::query()->create(array_merge(
            [
                'salon_id' => $salon->id,
                'name' => 'Legacy Verification User',
                'password' => Hash::make(
                    'legacy-verification-password'
                ),
                'role' => 'client',
                'active' => true,
            ],
            $attributes
        ));
    }
}
