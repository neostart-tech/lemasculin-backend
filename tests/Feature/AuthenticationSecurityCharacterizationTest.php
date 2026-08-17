<?php

namespace Tests\Feature;

use App\Services\Authentication\AuthenticationCodeService;
use App\Models\AuthenticationCode;
use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Salon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthenticationSecurityCharacterizationTest extends TestCase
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

    public function test_email_login_returns_token_without_internal_fields(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client',
            'email-login-password'
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => $user->email,
                'password' => 'email-login-password',
                'device_name' => 'phpunit-email',
            ]
        )
            ->assertOk()
            ->assertJsonStructure([
                'token',
                'user' => [
                    'id',
                    'name',
                    'email',
                    'role',
                ],
            ])
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonMissingPath('user.password')
            ->assertJsonMissingPath('user.salon_id');

        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_invalid_password_never_creates_token(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client',
            'correct-password'
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => $user->email,
                'password' => 'incorrect-password',
                'device_name' => 'phpunit-invalid',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_user_phone_can_login_with_exact_phone(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client',
            'phone-login-password'
        );

        $phone = '+22890112233';

        $user->update([
            'phone' => $phone,
        ]);

        $user->forceFill([
            'phone_verified_at' => now(),
        ])->save();

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => $phone,
                'password' => 'phone-login-password',
                'device_name' => 'phpunit-phone',
            ]
        )
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }

    public function test_phone_login_never_creates_account_implicitly(): void
    {
        $phone = '+22890223344';

        $client = $this->client(
            $this->leMasculin,
            $phone,
            null
        );

        $usersBefore = User::query()->count();

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => $phone,
                'password' => $phone,
                'device_name' => 'phpunit-no-account',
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

    public function test_client_link_cannot_authenticate_user_from_other_salon(): void
    {
        $foreignUser = $this->user(
            $this->sabEsthetic,
            'client',
            'foreign-user-password'
        );

        $phone = '+22890334455';

        $this->client(
            $this->leMasculin,
            $phone,
            $foreignUser
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => $phone,
                'password' => 'foreign-user-password',
                'device_name' => 'phpunit-cross-salon',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_phone_login_normalizes_common_formatting(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client',
            'normalized-phone-password'
        );

        $user->update([
            'phone' => '+228 90 44 55 66',
        ]);

        $user->forceFill([
            'phone_verified_at' => now(),
        ])->save();

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => '+22890445566',
                'password' => 'normalized-phone-password',
                'device_name' => 'phpunit-normalized-phone',
            ]
        )
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }

    public function test_forgot_password_response_does_not_enumerate_accounts(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client'
        );

        Log::spy();

        $known = $this->postForSalon(
            $this->leMasculin,
            '/api/auth/forgot-password',
            ['email' => $user->email]
        );

        $unknown = $this->postForSalon(
            $this->leMasculin,
            '/api/auth/forgot-password',
            ['email' => Str::uuid().'@example.test']
        );

        $this->assertSame(
            $known->getStatusCode(),
            $unknown->getStatusCode()
        );

        $this->assertSame(
            $known->json(),
            $unknown->json()
        );
    }

    public function test_forgot_password_never_exposes_reset_secret(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client'
        );

        Log::spy();

        $response = $this->postForSalon(
            $this->leMasculin,
            '/api/auth/forgot-password',
            ['email' => $user->email]
        );

        $response
            ->assertOk()
            ->assertJsonMissingPath('test_link')
            ->assertJsonMissingPath('token');

        $this->assertStringNotContainsString(
            'token=',
            $response->getContent()
        );
    }

    public function test_forgot_password_never_logs_reset_secret(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client'
        );

        Log::spy();

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/forgot-password',
            ['email' => $user->email]
        )->assertOk();

        Log::shouldNotHaveReceived('info');
    }

    public function test_expired_reset_token_is_rejected(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client',
            'old-password'
        );

        $code = $this->passwordResetCode(
            $user,
            now()->subSecond()
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/reset-password',
            [
                'email' => $user->email,
                'token' => $code,
                'password' => 'new-secure-password',
                'password_confirmation' => 'new-secure-password',
            ]
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'old-password',
                $user->fresh()->password
            )
        );

        $this->assertNotNull(
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->where(
                    'purpose',
                    AuthenticationCode::PURPOSE_PASSWORD_RESET
                )
                ->sole()
                ->consumed_at
        );
    }

    public function test_reset_password_is_scoped_to_current_salon(): void
    {
        $foreignUser = $this->user(
            $this->sabEsthetic,
            'client',
            'foreign-old-password'
        );

        $code = $this->passwordResetCode($foreignUser);

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/reset-password',
            [
                'email' => $foreignUser->email,
                'token' => $code,
                'password' => 'foreign-new-password',
                'password_confirmation' => 'foreign-new-password',
            ]
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'foreign-old-password',
                $foreignUser->fresh()->password
            )
        );

        $this->assertNull(
            AuthenticationCode::query()
                ->where('user_id', $foreignUser->id)
                ->sole()
                ->consumed_at
        );
    }

    public function test_reset_password_rejects_weak_password(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client',
            'strong-old-password'
        );

        $code = $this->passwordResetCode($user);

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/reset-password',
            [
                'email' => $user->email,
                'token' => $code,
                'password' => '1234',
                'password_confirmation' => '1234',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->assertTrue(
            Hash::check(
                'strong-old-password',
                $user->fresh()->password
            )
        );

        $this->assertNull(
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->sole()
                ->consumed_at
        );
    }

    public function test_reset_password_revokes_all_existing_tokens(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client',
            'token-old-password'
        );

        $user->createToken('first-device');
        $user->createToken('second-device');

        $this->assertSame(
            2,
            $user->tokens()->count()
        );

        $code = $this->passwordResetCode($user);

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/reset-password',
            [
                'email' => $user->email,
                'token' => $code,
                'password' => 'token-new-password',
                'password_confirmation' => 'token-new-password',
            ]
        )->assertOk();

        $this->assertSame(
            0,
            $user->tokens()->count()
        );
    }

    public function test_reset_token_is_single_use(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client',
            'single-use-old'
        );

        $code = $this->passwordResetCode($user);

        $payload = [
            'email' => $user->email,
            'token' => $code,
            'password' => 'single-use-new-password',
            'password_confirmation' => 'single-use-new-password',
        ];

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/reset-password',
            $payload
        )->assertOk();

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/reset-password',
            $payload
        )->assertBadRequest();
    }

    public function test_logout_revokes_only_current_token(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client'
        );

        $first = $user
            ->createToken('first-device')
            ->plainTextToken;

        $user->createToken('second-device');

        $this->withHeaders([
            'X-Salon-Slug' => $this->leMasculin->slug,
            'Authorization' => 'Bearer '.$first,
        ])
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->assertSame(
            1,
            $user->tokens()->count()
        );
    }

    public function test_login_is_rate_limited_after_repeated_failures(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client',
            'rate-limit-correct-password'
        );

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postForSalon(
                $this->leMasculin,
                '/api/auth/login',
                [
                    'email' => $user->email,
                    'password' => 'wrong-password',
                    'device_name' => 'rate-limit-device',
                ]
            )->assertUnprocessable();
        }

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => $user->email,
                'password' => 'wrong-password',
                'device_name' => 'rate-limit-device',
            ]
        )->assertStatus(429);
    }

    public function test_manager_cannot_create_admin_account(): void
    {
        $manager = $this->user(
            $this->leMasculin,
            'manager'
        );

        Sanctum::actingAs($manager);

        $this->postForSalon(
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'Unauthorized Admin',
                'email' => Str::uuid().'@example.test',
                'role' => 'admin',
                'password' => 'manager-cannot-create-admin',
                'password_confirmation' => (
                    'manager-cannot-create-admin'
                ),
            ]
        )->assertForbidden();
    }

    public function test_user_creation_rejects_unknown_role(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        Sanctum::actingAs($admin);

        $this->postForSalon(
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'Unknown Role',
                'email' => Str::uuid().'@example.test',
                'role' => 'super-owner',
                'password' => 'unknown-role-password',
                'password_confirmation' => (
                    'unknown-role-password'
                ),
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role']);
    }

    public function test_user_creation_uses_explicit_secure_password(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        Sanctum::actingAs($admin);

        $email = Str::uuid().'@example.test';
        $password = 'explicit-secure-password';

        $this->postForSalon(
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'Secure Staff',
                'email' => $email,
                'role' => 'staff',
                'password' => $password,
                'password_confirmation' => $password,
            ]
        )->assertCreated();

        $created = User::query()
            ->where('email', $email)
            ->firstOrFail();

        $this->assertTrue(
            Hash::check(
                $password,
                $created->password
            )
        );

        $this->assertFalse(
            Hash::check(
                'password',
                $created->password
            )
        );
    }

    public function test_user_creation_persists_active_status(): void
    {
        $this->assertTrue(
            Schema::hasColumn('users', 'active'),
            'La table users doit posséder un statut actif persistant.'
        );
    }

    public function test_user_show_route_is_implemented_for_same_salon(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        $target = $this->user(
            $this->leMasculin,
            'staff'
        );

        Sanctum::actingAs($admin);

        $this->getForSalon(
            $this->leMasculin,
            "/api/users/{$target->id}"
        )
            ->assertOk()
            ->assertJsonPath('id', $target->id)
            ->assertJsonMissingPath('salon_id')
            ->assertJsonMissingPath('password');
    }

    public function test_user_show_route_hides_other_salon_user(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        $foreign = $this->user(
            $this->sabEsthetic,
            'staff'
        );

        Sanctum::actingAs($admin);

        $this->getForSalon(
            $this->leMasculin,
            "/api/users/{$foreign->id}"
        )->assertNotFound();
    }

    public function test_manager_cannot_promote_user_to_admin(): void
    {
        $manager = $this->user(
            $this->leMasculin,
            'manager'
        );

        $target = $this->user(
            $this->leMasculin,
            'staff'
        );

        Sanctum::actingAs($manager);

        $this->putForSalon(
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => $target->name,
                'email' => $target->email,
                'role' => 'admin',
            ]
        )->assertForbidden();

        $this->assertSame(
            'staff',
            $target->fresh()->role
        );
    }

    public function test_user_update_rejects_unknown_role(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        $target = $this->user(
            $this->leMasculin,
            'staff'
        );

        Sanctum::actingAs($admin);

        $this->putForSalon(
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => $target->name,
                'email' => $target->email,
                'role' => 'invalid-role',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role']);

        $this->assertSame(
            'staff',
            $target->fresh()->role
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

    private function putForSalon(
        Salon $salon,
        string $uri,
        array $data
    ) {
        return $this
            ->withHeader('X-Salon-Slug', $salon->slug)
            ->putJson($uri, $data);
    }

    private function getForSalon(
        Salon $salon,
        string $uri
    ) {
        return $this
            ->withHeader('X-Salon-Slug', $salon->slug)
            ->getJson($uri);
    }

    private function user(
        Salon $salon,
        string $role,
        string $password = 'test-password'
    ): User {
        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => strtoupper($role).' '.Str::random(8),
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make($password),
            'role' => $role,
        ]);

        $user->forceFill([
            'email_verified_at' => now(),
        ])->save();

        return $user->fresh();
    }

    private function client(
        Salon $salon,
        string $phone,
        ?User $user
    ): Client {
        return Client::query()->create([
            'salon_id' => $salon->id,
            'user_id' => $user?->id,
            'first_name' => 'Authentication',
            'last_name' => Str::random(8),
            'email' => $user?->email,
            'phone' => $phone,
            'client_category_id' => $this->category->id,
            'loyalty_points' => 0,
        ]);
    }

    private function passwordResetCode(
        User $user,
        mixed $expiresAt = null
    ): string {
        $user = $this->verifyEmail($user);

        $plainCode = app(
            AuthenticationCodeService::class
        )->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            $user->email
        );

        if ($expiresAt !== null) {
            AuthenticationCode::query()
                ->where('salon_id', $user->salon_id)
                ->where('user_id', $user->id)
                ->where(
                    'channel',
                    AuthenticationCode::CHANNEL_EMAIL
                )
                ->where(
                    'purpose',
                    AuthenticationCode::PURPOSE_PASSWORD_RESET
                )
                ->whereNull('consumed_at')
                ->latest('id')
                ->firstOrFail()
                ->forceFill([
                    'expires_at' => $expiresAt,
                ])
                ->save();
        }

        return $plainCode;
    }

    private function verifyEmail(User $user): User
    {
        if ($user->email_verified_at === null) {
            $user->forceFill([
                'email_verified_at' => now(),
            ])->save();
        }

        return $user->fresh();
    }
}
