<?php

namespace Tests\Feature;

use App\Models\Salon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccountIdentityLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_login_uses_normalized_user_identity(): void
    {
        $salon = $this->salon();

        User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Email Identity',
            'email' => 'Login.Identity@Example.TEST',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ])->forceFill([
            'email_verified_at' => now(),
        ])->save();

        $response = $this->login(
            $salon,
            ' LOGIN.IDENTITY@example.test ',
            'identity-password'
        );

        $response
            ->assertOk()
            ->assertJsonStructure([
                'token',
                'user',
            ])
            ->assertJsonMissingPath('user.email_normalized')
            ->assertJsonMissingPath('user.phone_normalized');
    }

    public function test_phone_only_user_can_login_without_client_lookup(): void
    {
        $salon = $this->salon();

        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Phone Identity',
            'email' => null,
            'phone' => '+228 90 11 22 33',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);

        $user->forceFill([
            'phone_verified_at' => now(),
        ])->save();

        $this->assertDatabaseMissing(
            'clients',
            ['user_id' => $user->id]
        );

        $this->login(
            $salon,
            '+22890112233',
            'identity-password'
        )
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }

    public function test_phone_login_uses_normalized_user_identity(): void
    {
        $salon = $this->salon();

        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Formatted Phone',
            'email' => null,
            'phone' => '+228 (91) 11-22-33',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);

        $user->forceFill([
            'phone_verified_at' => now(),
        ])->save();

        $this->login(
            $salon,
            '00228 91 11 22 33',
            'identity-password'
        )
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }

    public function test_same_phone_in_two_salons_resolves_current_salon_user(): void
    {
        $firstSalon = $this->salon();
        $secondSalon = $this->secondSalon();

        $firstUser = $this->phoneUser(
            $firstSalon,
            'First Salon',
            '+228 92 11 22 33'
        );

        $secondUser = $this->phoneUser(
            $secondSalon,
            'Second Salon',
            '+228-92-11-22-33'
        );

        $this->login(
            $firstSalon,
            '+22892112233',
            'identity-password'
        )
            ->assertOk()
            ->assertJsonPath('user.id', $firstUser->id);

        $this->login(
            $secondSalon,
            '+22892112233',
            'identity-password'
        )
            ->assertOk()
            ->assertJsonPath('user.id', $secondUser->id);
    }

    public function test_phone_identity_from_other_salon_is_rejected(): void
    {
        $firstSalon = $this->salon();
        $secondSalon = $this->secondSalon();

        $this->phoneUser(
            $secondSalon,
            'Foreign Salon',
            '+228 93 11 22 33'
        );

        $this->login(
            $firstSalon,
            '+22893112233',
            'identity-password'
        )->assertUnprocessable();
    }

    public function test_inactive_phone_identity_is_rejected(): void
    {
        $salon = $this->salon();

        User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Inactive Phone',
            'email' => null,
            'phone' => '+228 22 21 23 45',
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => false,
        ])->forceFill([
            'phone_verified_at' => now(),
        ])->save();

        $this->login(
            $salon,
            '+22822212345',
            'identity-password'
        )->assertUnprocessable();
    }

    public function test_wrong_phone_password_is_rejected_without_token(): void
    {
        $salon = $this->salon();

        $user = $this->phoneUser(
            $salon,
            'Wrong Password',
            '+228 22 21 23 46'
        );

        $this->login(
            $salon,
            '+22822212346',
            'wrong-password'
        )->assertUnprocessable();

        $this->assertSame(
            0,
            $user->tokens()->count()
        );
    }

    public function test_unverified_identities_are_rejected_without_tokens(): void
    {
        $salon = $this->salon();

        $emailUser = User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Unverified Email',
            'email' => 'unverified-email@example.test',
            'email_verified_at' => null,
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);

        $phoneUser = User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Unverified Phone',
            'email' => null,
            'phone' => '+228 96 11 22 33',
            'phone_verified_at' => null,
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);

        $this->login(
            $salon,
            'unverified-email@example.test',
            'identity-password'
        )
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.email.0',
                'Identifiants incorrects.'
            );

        $this->login(
            $salon,
            '+22896112233',
            'identity-password'
        )
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.email.0',
                'Identifiants incorrects.'
            );

        $this->assertSame(
            0,
            $emailUser->tokens()->count()
        );

        $this->assertSame(
            0,
            $phoneUser->tokens()->count()
        );
    }

    private function phoneUser(
        Salon $salon,
        string $name,
        string $phone
    ): User {
        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => $name,
            'email' => null,
            'phone' => $phone,
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);

        $user->forceFill([
            'phone_verified_at' => now(),
        ])->save();

        return $user->fresh();
    }

    private function login(
        Salon $salon,
        string $identifier,
        string $password
    ) {
        return $this
            ->withHeader(
                'X-Salon-Slug',
                $salon->slug
            )
            ->postJson(
                '/api/auth/login',
                [
                    'email' => $identifier,
                    'password' => $password,
                    'device_name' => 'identity-test-device',
                ]
            );
    }

    private function salon(): Salon
    {
        return Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();
    }

    private function secondSalon(): Salon
    {
        return Salon::query()->firstOrCreate(
            ['slug' => 'sab-esthetic'],
            [
                'name' => 'Sab Esthetic',
                'domain' => null,
                'is_active' => true,
                'is_default' => false,
                'settings' => [
                    'timezone' => 'Africa/Lome',
                ],
            ]
        );
    }
}
