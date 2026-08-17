<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class SabEstheticLegacyPhoneE164TransitionTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION_PATH =
        'database/migrations/'
        .'2026_08_11_100500_migrate_sab_esthetic_legacy_phone_to_e164.php';

    public function test_it_converts_legacy_sab_phone_and_linked_client_to_e164(): void
    {
        [$salonId, $userId, $clientId] =
            $this->legacySabIdentity('90112233');

        $this->migration()->up();

        $this->assertDatabaseHas('users', [
            'id' => $userId,
            'salon_id' => $salonId,
            'phone' => '+22890112233',
            'phone_normalized' => '+22890112233',
            'phone_verified_at' => null,
        ]);

        $this->assertDatabaseHas('clients', [
            'id' => $clientId,
            'salon_id' => $salonId,
            'user_id' => $userId,
            'phone' => '+22890112233',
        ]);
    }

    public function test_transition_is_idempotent(): void
    {
        [$salonId, $userId, $clientId] =
            $this->legacySabIdentity('90112233');

        $migration = $this->migration();

        $migration->up();
        $migration->up();

        $this->assertSame(
            '+22890112233',
            DB::table('users')
                ->where('id', $userId)
                ->value('phone_normalized')
        );

        $this->assertSame(
            '+22890112233',
            DB::table('clients')
                ->where('id', $clientId)
                ->value('phone')
        );

        $this->assertSame(
            1,
            DB::table('users')
                ->where('salon_id', $salonId)
                ->where(
                    'phone_normalized',
                    '+22890112233'
                )
                ->count()
        );
    }

    public function test_transition_does_not_touch_other_salons(): void
    {
        $defaultSalonId = (int) DB::table('salons')
            ->where('slug', 'le-masculin')
            ->value('id');

        $userId = $this->createUser(
            $defaultSalonId,
            '90112233',
            'other-salon@example.test'
        );

        $this->migration()->up();

        $this->assertSame(
            '90112233',
            DB::table('users')
                ->where('id', $userId)
                ->value('phone_normalized')
        );
    }

    public function test_transition_rejects_invalid_legacy_togolese_number(): void
    {
        [, $userId, $clientId] =
            $this->legacySabIdentity('12345678');

        try {
            $this->migration()->up();

            $this->fail(
                'Invalid legacy TG phone should be rejected.'
            );
        } catch (RuntimeException) {
            $this->assertSame(
                '12345678',
                DB::table('users')
                    ->where('id', $userId)
                    ->value('phone_normalized')
            );

            $this->assertSame(
                '12345678',
                DB::table('clients')
                    ->where('id', $clientId)
                    ->value('phone')
            );
        }
    }

    public function test_transition_rejects_semantic_user_collision(): void
    {
        [$salonId, $legacyUserId] =
            $this->legacySabIdentity('90112233');

        $this->createUser(
            $salonId,
            '+22890112233',
            'existing-e164@example.test'
        );

        try {
            $this->migration()->up();

            $this->fail(
                'Equivalent E.164 identity collision should be rejected.'
            );
        } catch (RuntimeException) {
            $this->assertSame(
                '90112233',
                DB::table('users')
                    ->where('id', $legacyUserId)
                    ->value('phone_normalized')
            );
        }
    }

    public function test_transition_never_marks_phone_as_verified(): void
    {
        [, $userId] =
            $this->legacySabIdentity('90112233');

        $this->migration()->up();

        $this->assertNull(
            DB::table('users')
                ->where('id', $userId)
                ->value('phone_verified_at')
        );
    }

    public function test_down_does_not_reintroduce_ambiguous_national_number(): void
    {
        [, $userId] =
            $this->legacySabIdentity('90112233');

        $migration = $this->migration();

        $migration->up();
        $migration->down();

        $this->assertSame(
            '+22890112233',
            DB::table('users')
                ->where('id', $userId)
                ->value('phone_normalized')
        );
    }

    private function migration(): object
    {
        return require base_path(self::MIGRATION_PATH);
    }

    private function legacySabIdentity(
        string $phone
    ): array {
        $salonId = $this->createSalon(
            'Sab Esthetic',
            'sab-esthetic'
        );

        $userId = $this->createUser(
            $salonId,
            $phone,
            'legacy-sab@example.test'
        );

        $categoryId = DB::table('client_categories')
            ->insertGetId([
                'salon_id' => $salonId,
                'name' => 'Legacy '.uniqid('', true),
                'description' => null,
                'color' => '#000000',
                'discount_percentage' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $clientId = DB::table('clients')
            ->insertGetId([
                'salon_id' => $salonId,
                'user_id' => $userId,
                'first_name' => 'Legacy',
                'last_name' => 'Client',
                'email' => null,
                'phone' => $phone,
                'birthday' => null,
                'gender' => null,
                'loyalty_points' => 0,
                'client_category_id' => $categoryId,
                'preferences' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        return [
            $salonId,
            $userId,
            $clientId,
        ];
    }

    private function createSalon(
        string $name,
        string $slug
    ): int {
        return DB::table('salons')
            ->insertGetId([
                'name' => $name,
                'slug' => $slug,
                'domain' => null,
                'email' => null,
                'phone' => null,
                'address' => null,
                'logo' => null,
                'is_active' => true,
                'is_default' => false,
                'settings' => json_encode(
                    ['timezone' => 'Africa/Lome'],
                    JSON_THROW_ON_ERROR
                ),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function createUser(
        int $salonId,
        string $phone,
        string $email
    ): int {
        return DB::table('users')
            ->insertGetId([
                'salon_id' => $salonId,
                'name' => 'Legacy Phone User',
                'email' => $email,
                'email_normalized' => strtolower($email),
                'email_verified_at' => now(),
                'phone' => $phone,
                'phone_normalized' => $phone,
                'phone_verified_at' => null,
                'password' => Hash::make(
                    'legacy-phone-password'
                ),
                'role' => 'client',
                'active' => true,
                'remember_token' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
    }
}
