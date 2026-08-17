<?php

namespace Tests\Feature;

use App\Models\Salon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class VerifiedIdentityLoginTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();
    }

    public function test_unverified_email_identity_cannot_login(): void
    {
        $user = $this->user(
            email: 'unverified-email@example.test',
            emailVerified: false
        );

        $this->login(
            'unverified-email@example.test',
            'identity-password'
        )
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.email.0',
                'Identifiants incorrects.'
            );

        $this->assertSame(
            0,
            $user->tokens()->count()
        );
    }

    public function test_verified_email_identity_can_login(): void
    {
        $user = $this->user(
            email: 'verified-email@example.test',
            emailVerified: true
        );

        $this->login(
            ' VERIFIED-EMAIL@example.test ',
            'identity-password'
        )
            ->assertOk()
            ->assertJsonPath(
                'user.id',
                $user->id
            );
    }

    public function test_unverified_phone_identity_cannot_login(): void
    {
        $user = $this->user(
            email: null,
            phone: '+22890112501',
            phoneVerified: false
        );

        $this->login(
            '+228 90 11 25 01',
            'identity-password'
        )
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.email.0',
                'Identifiants incorrects.'
            );

        $this->assertSame(
            0,
            $user->tokens()->count()
        );
    }

    public function test_verified_phone_identity_can_login(): void
    {
        $user = $this->user(
            email: null,
            phone: '+22890112502',
            phoneVerified: true
        );

        $this->login(
            '00228 90 11 25 02',
            'identity-password'
        )
            ->assertOk()
            ->assertJsonPath(
                'user.id',
                $user->id
            );
    }

    public function test_dual_identity_with_only_email_verified_allows_only_email_login(): void
    {
        $user = $this->user(
            email: 'dual-email-verified@example.test',
            phone: '+22890112503',
            emailVerified: true,
            phoneVerified: false
        );

        $this->login(
            'dual-email-verified@example.test',
            'identity-password'
        )
            ->assertOk()
            ->assertJsonPath(
                'user.id',
                $user->id
            );

        $before = $user->tokens()->count();

        $this->login(
            '+22890112503',
            'identity-password'
        )
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.email.0',
                'Identifiants incorrects.'
            );

        $this->assertSame(
            $before,
            $user->tokens()->count()
        );
    }

    public function test_dual_identity_with_only_phone_verified_allows_only_phone_login(): void
    {
        $user = $this->user(
            email: 'dual-phone-verified@example.test',
            phone: '+22890112504',
            emailVerified: false,
            phoneVerified: true
        );

        $this->login(
            '+22890112504',
            'identity-password'
        )
            ->assertOk()
            ->assertJsonPath(
                'user.id',
                $user->id
            );

        $before = $user->tokens()->count();

        $this->login(
            'dual-phone-verified@example.test',
            'identity-password'
        )
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.email.0',
                'Identifiants incorrects.'
            );

        $this->assertSame(
            $before,
            $user->tokens()->count()
        );
    }

    public function test_inactive_verified_identity_cannot_login(): void
    {
        $user = $this->user(
            email: 'inactive-verified@example.test',
            emailVerified: true,
            active: false
        );

        $this->login(
            'inactive-verified@example.test',
            'identity-password'
        )
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.email.0',
                'Identifiants incorrects.'
            );

        $this->assertSame(
            0,
            $user->tokens()->count()
        );
    }

    public function test_unverified_identity_and_wrong_password_use_same_generic_error(): void
    {
        $unverified = $this->user(
            email: 'generic-unverified@example.test',
            emailVerified: false
        );

        $verified = $this->user(
            email: 'generic-wrong-password@example.test',
            emailVerified: true
        );

        $unverifiedResponse = $this->login(
            'generic-unverified@example.test',
            'identity-password'
        );

        $wrongPasswordResponse = $this->login(
            'generic-wrong-password@example.test',
            'wrong-password'
        );

        $unverifiedResponse
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.email.0',
                'Identifiants incorrects.'
            );

        $wrongPasswordResponse
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.email.0',
                'Identifiants incorrects.'
            );

        $this->assertSame(
            $unverifiedResponse->json('errors.email.0'),
            $wrongPasswordResponse->json('errors.email.0')
        );

        $this->assertSame(
            0,
            $unverified->tokens()->count()
        );

        $this->assertSame(
            0,
            $verified->tokens()->count()
        );
    }

    private function user(
        ?string $email = null,
        ?string $phone = null,
        bool $emailVerified = false,
        bool $phoneVerified = false,
        bool $active = true
    ): User {
        static $counter = 0;
        $counter++;

        $user = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Verified Login '.$counter,
            'email' => $email,
            'phone' => $phone,
            'password' => Hash::make(
                'identity-password'
            ),
            'role' => 'client',
            'active' => $active,
        ]);

        $user->forceFill([
            'email_verified_at' => $emailVerified
                ? now()
                : null,
            'phone_verified_at' => $phoneVerified
                ? now()
                : null,
        ])->save();

        return $user->fresh();
    }

    private function login(
        string $identifier,
        string $password
    ) {
        return $this
            ->withHeader(
                'X-Salon-Slug',
                $this->salon->slug
            )
            ->postJson(
                '/api/auth/login',
                [
                    'email' => $identifier,
                    'password' => $password,
                    'device_name' => 'verified-login-test-device',
                ]
            );
    }
}
