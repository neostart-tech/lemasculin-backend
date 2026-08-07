<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Salon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthenticationExtendedSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Salon $leMasculin;
    private Salon $sabEsthetic;
    private ClientCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leMasculin = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $this->sabEsthetic = Salon::query()->create([
            'name' => 'Sab Esthetic',
            'slug' => 'sab-esthetic',
            'domain' => null,
            'is_active' => true,
            'is_default' => false,
            'settings' => [
                'timezone' => 'Africa/Lome',
            ],
        ]);

        $this->category = ClientCategory::query()->firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );
    }

    public function test_email_login_is_case_insensitive_and_trimmed(): void
    {
        $user = $this->user(
            $this->leMasculin,
            password: 'case-login-password'
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => '  '.strtoupper($user->email).'  ',
                'password' => 'case-login-password',
                'device_name' => 'case-device',
            ]
        )
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }

    public function test_inactive_user_cannot_login_with_email(): void
    {
        $user = $this->user(
            $this->leMasculin,
            password: 'inactive-email-password',
            active: false
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => $user->email,
                'password' => 'inactive-email-password',
                'device_name' => 'inactive-email-device',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_inactive_user_cannot_login_with_phone(): void
    {
        $user = $this->user(
            $this->leMasculin,
            password: 'inactive-phone-password',
            active: false
        );

        $phone = '+228 90 10 20 30';

        $this->client(
            $this->leMasculin,
            $phone,
            $user
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => '+22890102030',
                'password' => 'inactive-phone-password',
                'device_name' => 'inactive-phone-device',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_phone_login_accepts_parentheses_spaces_and_dashes(): void
    {
        $user = $this->user(
            $this->leMasculin,
            password: 'formatted-phone-password'
        );

        $this->client(
            $this->leMasculin,
            '+228 (90) 12-34-56',
            $user
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => '+22890123456',
                'password' => 'formatted-phone-password',
                'device_name' => 'formatted-phone-device',
            ]
        )
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }

    public function test_ambiguous_normalized_phone_is_rejected(): void
    {
        $first = $this->user(
            $this->leMasculin,
            password: 'first-phone-password'
        );

        $second = $this->user(
            $this->leMasculin,
            password: 'second-phone-password'
        );

        $this->client(
            $this->leMasculin,
            '+228 90 11 22 33',
            $first
        );

        $this->client(
            $this->leMasculin,
            '+228-90-11-22-33',
            $second
        );

        foreach (
            [
                'first-phone-password',
                'second-phone-password',
            ] as $password
        ) {
            $this->postForSalon(
                $this->leMasculin,
                '/api/auth/login',
                [
                    'email' => '+22890112233',
                    'password' => $password,
                    'device_name' => 'ambiguous-phone-device',
                ]
            )
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['email']);
        }

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_linked_phone_is_rejected_when_unlinked_duplicate_exists(): void
    {
        $user = $this->user(
            $this->leMasculin,
            password: 'linked-duplicate-password'
        );

        $this->client(
            $this->leMasculin,
            '+228 91 22 33 44',
            $user
        );

        $this->client(
            $this->leMasculin,
            '+228-91-22-33-44',
            null
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => '+22891223344',
                'password' => 'linked-duplicate-password',
                'device_name' => 'linked-unlinked-duplicate',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_invalid_phone_never_creates_user_or_client_link(): void
    {
        $client = $this->client(
            $this->leMasculin,
            'not-a-phone',
            null
        );

        $usersBefore = User::query()->count();

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => 'not-a-phone',
                'password' => 'not-a-phone',
                'device_name' => 'invalid-phone-device',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertSame(
            $usersBefore,
            User::query()->count()
        );

        $this->assertNull(
            $client->fresh()->user_id
        );
    }

    public function test_login_requires_identifier(): void
    {
        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'password' => 'missing-identifier-password',
                'device_name' => 'missing-identifier-device',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_login_requires_password(): void
    {
        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => Str::uuid().'@example.test',
                'device_name' => 'missing-password-device',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_login_requires_device_name(): void
    {
        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => Str::uuid().'@example.test',
                'password' => 'missing-device-password',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['device_name']);
    }

    public function test_login_rejects_oversized_device_name(): void
    {
        $user = $this->user($this->leMasculin);

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => $user->email,
                'password' => 'test-password',
                'device_name' => str_repeat('a', 256),
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['device_name']);
    }

    public function test_successful_login_stores_requested_device_name(): void
    {
        $user = $this->user(
            $this->leMasculin,
            password: 'device-name-password'
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => $user->email,
                'password' => 'device-name-password',
                'device_name' => 'Sebastien Ubuntu Firefox',
            ]
        )->assertOk();

        $this->assertDatabaseHas(
            'personal_access_tokens',
            [
                'tokenable_type' => User::class,
                'tokenable_id' => $user->id,
                'name' => 'Sebastien Ubuntu Firefox',
            ]
        );
    }

    public function test_failed_login_does_not_change_account_or_client(): void
    {
        $user = $this->user(
            $this->leMasculin,
            password: 'unchanged-password'
        );

        $client = $this->client(
            $this->leMasculin,
            '+22890010203',
            $user
        );

        $userUpdatedAt = $user->updated_at;
        $clientUpdatedAt = $client->updated_at;

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => $client->phone,
                'password' => 'wrong-password',
                'device_name' => 'failed-login-device',
            ]
        )->assertUnprocessable();

        $this->assertTrue(
            $user->fresh()->updated_at->equalTo($userUpdatedAt)
        );

        $this->assertTrue(
            $client->fresh()->updated_at->equalTo(
                $clientUpdatedAt
            )
        );

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_login_rate_limit_is_isolated_by_salon(): void
    {
        $identifier = Str::uuid().'@example.test';

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postForSalon(
                $this->leMasculin,
                '/api/auth/login',
                [
                    'email' => $identifier,
                    'password' => 'wrong-password',
                    'device_name' => 'rate-limit-primary',
                ]
            )->assertUnprocessable();
        }

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => $identifier,
                'password' => 'wrong-password',
                'device_name' => 'rate-limit-primary',
            ]
        )->assertStatus(429);

        $this->postForSalon(
            $this->sabEsthetic,
            '/api/auth/login',
            [
                'email' => $identifier,
                'password' => 'wrong-password',
                'device_name' => 'rate-limit-secondary',
            ]
        )->assertUnprocessable();
    }

    public function test_recovery_endpoint_is_rate_limited(): void
    {
        $email = Str::uuid().'@example.test';

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postForSalon(
                $this->leMasculin,
                '/api/auth/forgot-password',
                ['email' => $email]
            )->assertOk();
        }

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/forgot-password',
            ['email' => $email]
        )->assertStatus(429);
    }

    public function test_unknown_recovery_request_does_not_create_token(): void
    {
        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/forgot-password',
            ['email' => Str::uuid().'@example.test']
        )->assertOk();

        $this->assertDatabaseCount(
            'password_reset_tokens',
            0
        );
    }

    public function test_recovery_token_is_hashed_and_replaced(): void
    {
        $user = $this->user($this->leMasculin);

        DB::table('password_reset_tokens')->insert([
            'salon_id' => $this->leMasculin->id,
            'email' => mb_strtolower($user->email),
            'token' => Hash::make('old-reset-secret'),
            'created_at' => now()->subMinute(),
        ]);

        $before = DB::table('password_reset_tokens')
            ->where('salon_id', $this->leMasculin->id)
            ->where('email', mb_strtolower($user->email))
            ->firstOrFail();

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/forgot-password',
            ['email' => $user->email]
        )->assertOk();

        $after = DB::table('password_reset_tokens')
            ->where('salon_id', $this->leMasculin->id)
            ->where('email', mb_strtolower($user->email))
            ->firstOrFail();

        $this->assertSame(
            (int) $before->id,
            (int) $after->id
        );

        $this->assertNotSame(
            $before->token,
            $after->token
        );

        $this->assertFalse(
            Hash::check(
                'old-reset-secret',
                $after->token
            )
        );

        $this->assertDatabaseCount(
            'password_reset_tokens',
            1
        );
    }

    public function test_wrong_reset_token_keeps_password_and_token_row(): void
    {
        $user = $this->user(
            $this->leMasculin,
            password: 'wrong-token-old-password'
        );

        $this->resetToken(
            $this->leMasculin,
            $user->email,
            'correct-reset-token'
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/reset-password',
            [
                'email' => $user->email,
                'token' => 'wrong-reset-token',
                'password' => 'wrong-token-new-password',
                'password_confirmation' => (
                    'wrong-token-new-password'
                ),
            ]
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'wrong-token-old-password',
                $user->fresh()->password
            )
        );

        $this->assertDatabaseHas(
            'password_reset_tokens',
            [
                'salon_id' => $this->leMasculin->id,
                'email' => mb_strtolower($user->email),
            ]
        );
    }

    public function test_reset_rejects_mismatched_confirmation(): void
    {
        $user = $this->user(
            $this->leMasculin,
            password: 'confirmation-old-password'
        );

        $this->resetToken(
            $this->leMasculin,
            $user->email,
            'confirmation-reset-token'
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/reset-password',
            [
                'email' => $user->email,
                'token' => 'confirmation-reset-token',
                'password' => 'confirmation-new-password',
                'password_confirmation' => (
                    'different-new-password'
                ),
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->assertTrue(
            Hash::check(
                'confirmation-old-password',
                $user->fresh()->password
            )
        );
    }

    public function test_reset_accepts_exactly_eight_character_password(): void
    {
        $user = $this->user(
            $this->leMasculin,
            password: 'eight-old-password'
        );

        $this->resetToken(
            $this->leMasculin,
            $user->email,
            'eight-character-reset'
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/reset-password',
            [
                'email' => $user->email,
                'token' => 'eight-character-reset',
                'password' => 'Abcd1234',
                'password_confirmation' => 'Abcd1234',
            ]
        )->assertOk();

        $this->assertTrue(
            Hash::check(
                'Abcd1234',
                $user->fresh()->password
            )
        );
    }

    public function test_valid_non_expired_token_is_accepted(): void
    {
        $user = $this->user(
            $this->leMasculin,
            password: 'fresh-token-old-password'
        );

        $this->resetToken(
            $this->leMasculin,
            $user->email,
            'fresh-reset-token',
            now()->subMinutes(59)
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/reset-password',
            [
                'email' => $user->email,
                'token' => 'fresh-reset-token',
                'password' => 'fresh-token-new-password',
                'password_confirmation' => (
                    'fresh-token-new-password'
                ),
            ]
        )->assertOk();

        $this->assertTrue(
            Hash::check(
                'fresh-token-new-password',
                $user->fresh()->password
            )
        );
    }

    public function test_reset_only_consumes_matching_salon_token(): void
    {
        $user = $this->user(
            $this->leMasculin,
            password: 'tenant-reset-old-password'
        );

        $email = mb_strtolower($user->email);

        $this->resetToken(
            $this->leMasculin,
            $email,
            'primary-salon-token'
        );

        $this->resetToken(
            $this->sabEsthetic,
            $email,
            'secondary-salon-token'
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/reset-password',
            [
                'email' => $email,
                'token' => 'primary-salon-token',
                'password' => 'tenant-reset-new-password',
                'password_confirmation' => (
                    'tenant-reset-new-password'
                ),
            ]
        )->assertOk();

        $this->assertDatabaseMissing(
            'password_reset_tokens',
            [
                'salon_id' => $this->leMasculin->id,
                'email' => $email,
            ]
        );

        $this->assertDatabaseHas(
            'password_reset_tokens',
            [
                'salon_id' => $this->sabEsthetic->id,
                'email' => $email,
            ]
        );
    }

    public function test_reset_token_for_other_email_is_rejected(): void
    {
        $first = $this->user(
            $this->leMasculin,
            password: 'first-email-old-password'
        );

        $second = $this->user(
            $this->leMasculin,
            password: 'second-email-old-password'
        );

        $this->resetToken(
            $this->leMasculin,
            $first->email,
            'first-email-reset-token'
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/reset-password',
            [
                'email' => $second->email,
                'token' => 'first-email-reset-token',
                'password' => 'second-email-new-password',
                'password_confirmation' => (
                    'second-email-new-password'
                ),
            ]
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'second-email-old-password',
                $second->fresh()->password
            )
        );
    }

    public function test_forgot_password_never_changes_current_password(): void
    {
        $user = $this->user(
            $this->leMasculin,
            password: 'unchanged-recovery-password'
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/forgot-password',
            ['email' => $user->email]
        )->assertOk();

        $this->assertTrue(
            Hash::check(
                'unchanged-recovery-password',
                $user->fresh()->password
            )
        );
    }

    private function postForSalon(
        Salon $salon,
        string $uri,
        array $data
    ) {
        return $this
            ->withHeader('X-Salon-Slug', $salon->slug)
            ->postJson($uri, $data);
    }

    private function user(
        Salon $salon,
        string $role = 'client',
        string $password = 'test-password',
        bool $active = true
    ): User {
        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => strtoupper($role).' '.Str::random(8),
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make($password),
            'role' => $role,
            'active' => $active,
        ]);
    }

    private function client(
        Salon $salon,
        string $phone,
        ?User $user
    ): Client {
        return Client::query()->create([
            'salon_id' => $salon->id,
            'user_id' => $user?->id,
            'first_name' => 'Extended',
            'last_name' => Str::random(8),
            'email' => $user?->email,
            'phone' => $phone,
            'client_category_id' => $this->category->id,
            'loyalty_points' => 0,
        ]);
    }

    private function resetToken(
        Salon $salon,
        string $email,
        string $plainToken,
        mixed $createdAt = null
    ): void {
        DB::table('password_reset_tokens')->updateOrInsert(
            [
                'salon_id' => $salon->id,
                'email' => mb_strtolower($email),
            ],
            [
                'token' => Hash::make($plainToken),
                'created_at' => $createdAt ?? now(),
            ]
        );
    }
}
