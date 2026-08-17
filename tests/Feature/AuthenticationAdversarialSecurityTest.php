<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Notification;
use App\Services\Authentication\AuthenticationCodeService;
use App\Models\AuthenticationCode;
use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Salon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthenticationAdversarialSecurityTest extends TestCase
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

    public function test_old_token_cannot_be_reused_after_admin_password_change(): void
    {
        $admin = $this->user($this->leMasculin, 'admin');
        $target = $this->user(
            $this->leMasculin,
            'staff',
            'old-password-value'
        );

        $oldToken = $target
            ->createToken('old-target-device')
            ->plainTextToken;

        $this->putAs(
            $admin,
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => $target->name,
                'email' => $target->email,
                'role' => 'staff',
                'password' => 'new-password-value',
                'password_confirmation' => 'new-password-value',
            ]
        )->assertOk();

        $this->assertTokenRevoked($oldToken);

        $this->getAsToken(
            $oldToken,
            $this->leMasculin,
            '/api/auth/me'
        )->assertUnauthorized();
    }

    public function test_old_token_stays_invalid_after_deactivation_and_reactivation(): void
    {
        $admin = $this->user($this->leMasculin, 'admin');
        $target = $this->user($this->leMasculin, 'staff');

        $oldToken = $target
            ->createToken('before-deactivation')
            ->plainTextToken;

        $this->putAs(
            $admin,
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => $target->name,
                'email' => $target->email,
                'role' => 'staff',
                'active' => false,
            ]
        )->assertOk();

        $this->putAs(
            $admin,
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => $target->name,
                'email' => $target->email,
                'role' => 'staff',
                'active' => true,
            ]
        )->assertOk();

        $this->assertTokenRevoked($oldToken);

        $this->getAsToken(
            $oldToken,
            $this->leMasculin,
            '/api/auth/me'
        )->assertUnauthorized();
    }

    public function test_old_token_cannot_be_reused_after_role_change(): void
    {
        $admin = $this->user($this->leMasculin, 'admin');
        $target = $this->user($this->leMasculin, 'manager');

        $oldToken = $target
            ->createToken('manager-before-demotion')
            ->plainTextToken;

        $this->putAs(
            $admin,
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => $target->name,
                'email' => $target->email,
                'role' => 'staff',
            ]
        )->assertOk();

        $this->assertTokenRevoked($oldToken);

        $this->getAsToken(
            $oldToken,
            $this->leMasculin,
            '/api/auth/me'
        )->assertUnauthorized();
    }

    public function test_deleted_user_token_cannot_be_reused(): void
    {
        $admin = $this->user($this->leMasculin, 'admin');
        $target = $this->user($this->leMasculin, 'staff');

        $oldToken = $target
            ->createToken('deleted-user-device')
            ->plainTextToken;

        $this->deleteAs(
            $admin,
            $this->leMasculin,
            "/api/users/{$target->id}"
        )->assertNoContent();

        $this->assertTokenRevoked($oldToken);

        $this->getAsToken(
            $oldToken,
            $this->leMasculin,
            '/api/auth/me'
        )->assertUnauthorized();
    }

    public function test_self_password_change_invalidates_current_bearer_token(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin',
            'self-old-password'
        );

        $token = $admin
            ->createToken('self-password-device')
            ->plainTextToken;

        $this->withHeaders(
            $this->headersForToken(
                $token,
                $this->leMasculin
            )
        )
            ->putJson(
                "/api/users/{$admin->id}",
                [
                    'name' => $admin->name,
                    'email' => $admin->email,
                    'role' => 'admin',
                    'password' => 'self-new-password',
                    'password_confirmation' => 'self-new-password',
                ]
            )
            ->assertOk();

        $this->assertTokenRevoked($token);

        $this->getAsToken(
            $token,
            $this->leMasculin,
            '/api/auth/me'
        )->assertUnauthorized();

        $this->assertTrue(
            Hash::check(
                'self-new-password',
                $admin->fresh()->password
            )
        );
    }

    public function test_inactive_user_recovery_does_not_create_reset_token(): void
    {
        Notification::fake();

        $user = $this->verifyEmail(
            $this->user(
                $this->leMasculin,
                'client',
                'inactive-recovery-password',
                false
            )
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/forgot-password',
            ['email' => $user->email]
        )->assertOk();

        $this->assertSame(
            0,
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->count()
        );

        Notification::assertNothingSent();
    }

    public function test_inactive_user_reset_token_cannot_change_password(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client',
            'inactive-old-password',
            false
        );

        $code = $this->passwordResetCode($user);

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/reset-password',
            [
                'email' => $user->email,
                'token' => $code,
                'password' => 'inactive-new-password',
                'password_confirmation' => 'inactive-new-password',
            ]
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'inactive-old-password',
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

    public function test_email_login_rate_limit_canonicalizes_case_and_whitespace(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client',
            'correct-email-password'
        );

        $variants = [
            $user->email,
            strtoupper($user->email),
            ' '.$user->email,
            $user->email.' ',
            ' '.strtoupper($user->email).' ',
        ];

        foreach ($variants as $identifier) {
            $this->postForSalon(
                $this->leMasculin,
                '/api/auth/login',
                [
                    'email' => $identifier,
                    'password' => 'wrong-password',
                    'device_name' => 'email-rate-limit-device',
                ]
            )->assertUnprocessable();
        }

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => $user->email,
                'password' => 'wrong-password',
                'device_name' => 'email-rate-limit-device',
            ]
        )->assertStatus(429);
    }

    public function test_phone_login_rate_limit_canonicalizes_formatting(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client',
            'correct-phone-password'
        );

        $user->update([
            'phone' => '+228 90 11 22 33',
        ]);

        $variants = [
            '+22890112233',
            '+228 90 11 22 33',
            '+228-90-11-22-33',
            '+228 (90) 11 22 33',
            '00228 90 11 22 33',
        ];

        foreach ($variants as $identifier) {
            $this->postForSalon(
                $this->leMasculin,
                '/api/auth/login',
                [
                    'email' => $identifier,
                    'password' => 'wrong-password',
                    'device_name' => 'phone-rate-limit-device',
                ]
            )->assertUnprocessable();
        }

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => '+22890112233',
                'password' => 'wrong-password',
                'device_name' => 'phone-rate-limit-device',
            ]
        )->assertStatus(429);
    }

    public function test_recovery_rate_limit_canonicalizes_email_case(): void
    {
        $user = $this->user($this->leMasculin);

        $variants = [
            $user->email,
            strtoupper($user->email),
            $user->email,
            strtoupper($user->email),
            $user->email,
        ];

        foreach ($variants as $email) {
            $this->postForSalon(
                $this->leMasculin,
                '/api/auth/forgot-password',
                ['email' => $email]
            )->assertOk();
        }

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/forgot-password',
            ['email' => strtoupper($user->email)]
        )->assertStatus(429);
    }

    public function test_manager_cannot_create_admin_using_uppercase_role(): void
    {
        $manager = $this->user(
            $this->leMasculin,
            'manager'
        );

        $this->postAs(
            $manager,
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'Uppercase Admin',
                'email' => Str::uuid().'@example.test',
                'role' => 'ADMIN',
                'password' => 'uppercase-admin-password',
                'password_confirmation' => 'uppercase-admin-password',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role']);
    }

    public function test_manager_cannot_create_admin_using_whitespace_role(): void
    {
        $manager = $this->user(
            $this->leMasculin,
            'manager'
        );

        $email = Str::uuid().'@example.test';

        /*
         * Laravel trims input strings before validation. Therefore
         * " admin " becomes "admin" and reaches the authorization guard.
         * A 403 is the correct secure outcome for a manager.
         */
        $this->postAs(
            $manager,
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'Whitespace Admin',
                'email' => $email,
                'role' => ' admin ',
                'password' => 'whitespace-admin-password',
                'password_confirmation' => 'whitespace-admin-password',
            ]
        )->assertForbidden();

        $this->assertDatabaseMissing('users', [
            'email' => $email,
        ]);
    }

    public function test_manager_cannot_promote_using_uppercase_admin_role(): void
    {
        $manager = $this->user(
            $this->leMasculin,
            'manager'
        );

        $target = $this->user(
            $this->leMasculin,
            'staff'
        );

        $this->putAs(
            $manager,
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => $target->name,
                'email' => $target->email,
                'role' => 'ADMIN',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role']);

        $this->assertSame(
            'staff',
            $target->fresh()->role
        );
    }

    public function test_manager_cannot_inject_array_as_role(): void
    {
        $manager = $this->user(
            $this->leMasculin,
            'manager'
        );

        $this->postAs(
            $manager,
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'Array Role',
                'email' => Str::uuid().'@example.test',
                'role' => ['admin'],
                'password' => 'array-role-password',
                'password_confirmation' => 'array-role-password',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role']);
    }

    public function test_user_creation_ignores_foreign_salon_id_injection(): void
    {
        $admin = $this->user($this->leMasculin, 'admin');
        $email = Str::uuid().'@example.test';

        $response = $this->postAs(
            $admin,
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'Injected Salon',
                'email' => $email,
                'role' => 'staff',
                'password' => 'injected-salon-password',
                'password_confirmation' => 'injected-salon-password',
                'salon_id' => $this->sabEsthetic->id,
            ]
        )
            ->assertCreated()
            ->assertJsonMissingPath('salon_id');

        $createdId = (int) $response->json('id');

        $this->assertDatabaseHas('users', [
            'id' => $createdId,
            'salon_id' => $this->leMasculin->id,
            'email' => $email,
        ]);

        $this->assertDatabaseMissing('users', [
            'id' => $createdId,
            'salon_id' => $this->sabEsthetic->id,
        ]);
    }

    public function test_user_update_ignores_foreign_salon_id_injection(): void
    {
        $admin = $this->user($this->leMasculin, 'admin');
        $target = $this->user($this->leMasculin, 'staff');

        $this->putAs(
            $admin,
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => 'Still Local',
                'email' => $target->email,
                'role' => 'staff',
                'salon_id' => $this->sabEsthetic->id,
            ]
        )->assertOk();

        $target->refresh();

        $this->assertSame(
            (int) $this->leMasculin->id,
            (int) $target->salon_id
        );
    }

    public function test_salon_header_spoof_does_not_change_authenticated_identity(): void
    {
        $admin = $this->user($this->leMasculin, 'admin');

        $token = $admin
            ->createToken('spoofed-salon-device')
            ->plainTextToken;

        $this->getAsToken(
            $token,
            $this->sabEsthetic,
            '/api/auth/me'
        )
            ->assertOk()
            ->assertJsonPath('id', $admin->id);
    }

    public function test_salon_header_spoof_cannot_manage_foreign_user(): void
    {
        $admin = $this->user($this->leMasculin, 'admin');
        $foreign = $this->user($this->sabEsthetic, 'staff');

        $token = $admin
            ->createToken('foreign-user-spoof-device')
            ->plainTextToken;

        $this->withHeaders(
            $this->headersForToken(
                $token,
                $this->sabEsthetic
            )
        )
            ->putJson(
                "/api/users/{$foreign->id}",
                [
                    'name' => 'Compromised',
                    'email' => $foreign->email,
                    'role' => 'staff',
                ]
            )
            ->assertNotFound();

        $this->assertNotSame(
            'Compromised',
            $foreign->fresh()->name
        );
    }

    public function test_same_phone_in_two_salons_authenticates_only_local_user(): void
    {
        $masculinUser = $this->user(
            $this->leMasculin,
            'client',
            'masculin-phone-password'
        );

        $sabUser = $this->user(
            $this->sabEsthetic,
            'client',
            'sab-phone-password'
        );

        $masculinUser->update([
            'phone' => '+228 90 31 32 33',
        ]);

        $sabUser->update([
            'phone' => '+228-90-31-32-33',
        ]);

        $masculinUser->forceFill([
            'phone_verified_at' => now(),
        ])->save();

        $sabUser->forceFill([
            'phone_verified_at' => now(),
        ])->save();

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => '+22890313233',
                'password' => 'masculin-phone-password',
                'device_name' => 'masculin-same-phone',
            ]
        )
            ->assertOk()
            ->assertJsonPath(
                'user.id',
                $masculinUser->id
            );

        $this->postForSalon(
            $this->sabEsthetic,
            '/api/auth/login',
            [
                'email' => '+22890313233',
                'password' => 'sab-phone-password',
                'device_name' => 'sab-same-phone',
            ]
        )
            ->assertOk()
            ->assertJsonPath(
                'user.id',
                $sabUser->id
            );
    }

    public function test_foreign_salon_duplicate_phone_does_not_create_local_ambiguity(): void
    {
        $local = $this->user(
            $this->leMasculin,
            'client',
            'local-duplicate-password'
        );

        $foreign = $this->user(
            $this->sabEsthetic,
            'client',
            'foreign-duplicate-password'
        );

        $local->update([
            'phone' => '+228 90 41 42 43',
        ]);

        $foreign->update([
            'phone' => '+228-90-41-42-43',
        ]);

        $local->forceFill([
            'phone_verified_at' => now(),
        ])->save();

        $foreign->forceFill([
            'phone_verified_at' => now(),
        ])->save();

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => '+22890414243',
                'password' => 'local-duplicate-password',
                'device_name' => 'local-duplicate-device',
            ]
        )
            ->assertOk()
            ->assertJsonPath(
                'user.id',
                $local->id
            );
    }

    public function test_manager_cannot_update_existing_admin(): void
    {
        $manager = $this->user(
            $this->leMasculin,
            'manager'
        );

        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        $this->putAs(
            $manager,
            $this->leMasculin,
            "/api/users/{$admin->id}",
            [
                'name' => 'Manager Controlled Admin',
                'email' => $admin->email,
                'role' => 'admin',
            ]
        )->assertForbidden();

        $this->assertNotSame(
            'Manager Controlled Admin',
            $admin->fresh()->name
        );
    }

    public function test_wrong_login_does_not_revoke_existing_valid_token(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client',
            'existing-session-password'
        );

        $token = $user
            ->createToken('existing-session')
            ->plainTextToken;

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/login',
            [
                'email' => $user->email,
                'password' => 'wrong-password',
                'device_name' => 'failed-new-session',
            ]
        )->assertUnprocessable();

        $this->getAsToken(
            $token,
            $this->leMasculin,
            '/api/auth/me'
        )->assertOk();
    }

    public function test_forgot_password_request_does_not_revoke_existing_session(): void
    {
        Notification::fake();

        $user = $this->verifyEmail(
            $this->user($this->leMasculin)
        );

        $token = $user
            ->createToken('session-before-recovery')
            ->plainTextToken;

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/forgot-password',
            ['email' => $user->email]
        )->assertOk();

        $this->getAsToken(
            $token,
            $this->leMasculin,
            '/api/auth/me'
        )->assertOk();

        $this->assertSame(
            1,
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->whereNull('consumed_at')
                ->count()
        );
    }

    public function test_wrong_reset_token_does_not_revoke_existing_session(): void
    {
        $user = $this->user(
            $this->leMasculin,
            'client',
            'wrong-reset-session-password'
        );

        $token = $user
            ->createToken('session-before-wrong-reset')
            ->plainTextToken;

        $code = $this->passwordResetCode($user);
        $wrongCode = $code === '000000'
            ? '000001'
            : '000000';

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/reset-password',
            [
                'email' => $user->email,
                'token' => $wrongCode,
                'password' => 'wrong-reset-new-password',
                'password_confirmation' => 'wrong-reset-new-password',
            ]
        )->assertBadRequest();

        $this->getAsToken(
            $token,
            $this->leMasculin,
            '/api/auth/me'
        )->assertOk();

        $record = AuthenticationCode::query()
            ->where('user_id', $user->id)
            ->where(
                'purpose',
                AuthenticationCode::PURPOSE_PASSWORD_RESET
            )
            ->sole();

        $this->assertSame(1, $record->attempts);
        $this->assertNull($record->consumed_at);
    }

    public function test_new_recovery_request_invalidates_previous_reset_secret(): void
    {
        Notification::fake();

        $user = $this->user(
            $this->leMasculin,
            'client',
            'replacement-old-password'
        );

        $previousCode = $this->passwordResetCode($user);

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/forgot-password',
            ['email' => $user->email]
        )->assertOk();

        $records = AuthenticationCode::query()
            ->where('user_id', $user->id)
            ->where(
                'purpose',
                AuthenticationCode::PURPOSE_PASSWORD_RESET
            )
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $records);
        $this->assertNotNull(
            $records->first()->consumed_at
        );
        $this->assertNull(
            $records->last()->consumed_at
        );

        $this->postForSalon(
            $this->leMasculin,
            '/api/auth/reset-password',
            [
                'email' => $user->email,
                'token' => $previousCode,
                'password' => 'replacement-new-password',
                'password_confirmation' => 'replacement-new-password',
            ]
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'replacement-old-password',
                $user->fresh()->password
            )
        );
    }

    public function test_random_bearer_token_is_rejected(): void
    {
        $this->getAsToken(
            '1|'.Str::random(80),
            $this->leMasculin,
            '/api/auth/me'
        )->assertUnauthorized();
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

    private function postAs(
        User $user,
        Salon $salon,
        string $uri,
        array $data
    ) {
        $this->forgetAuthenticationState();

        $token = $user
            ->createToken('adversarial-post')
            ->plainTextToken;

        return $this
            ->withHeaders(
                $this->headersForToken($token, $salon)
            )
            ->postJson($uri, $data);
    }

    private function putAs(
        User $user,
        Salon $salon,
        string $uri,
        array $data
    ) {
        $this->forgetAuthenticationState();

        $token = $user
            ->createToken('adversarial-put')
            ->plainTextToken;

        return $this
            ->withHeaders(
                $this->headersForToken($token, $salon)
            )
            ->putJson($uri, $data);
    }

    private function deleteAs(
        User $user,
        Salon $salon,
        string $uri
    ) {
        $this->forgetAuthenticationState();

        $token = $user
            ->createToken('adversarial-delete')
            ->plainTextToken;

        return $this
            ->withHeaders(
                $this->headersForToken($token, $salon)
            )
            ->deleteJson($uri);
    }

    private function getAsToken(
        string $token,
        Salon $salon,
        string $uri
    ) {
        $this->forgetAuthenticationState();

        return $this
            ->withHeaders(
                $this->headersForToken($token, $salon)
            )
            ->getJson($uri);
    }

    private function assertTokenRevoked(
        string $plainTextToken
    ): void {
        [$tokenId] = explode('|', $plainTextToken, 2);

        $this->assertDatabaseMissing(
            'personal_access_tokens',
            ['id' => (int) $tokenId]
        );
    }

    private function forgetAuthenticationState(): void
    {
        /*
         * RequestGuard keeps the resolved user for the lifetime of a guard
         * instance. Feature tests issue several HTTP requests in one method,
         * so recreate guards before testing a different Bearer token.
         */
        $this->app['auth']->forgetGuards();
    }

    private function headersForToken(
        string $token,
        Salon $salon
    ): array {
        return [
            'Authorization' => 'Bearer '.$token,
            'X-Salon-Slug' => $salon->slug,
        ];
    }

    private function user(
        Salon $salon,
        string $role = 'client',
        string $password = 'test-password',
        bool $active = true
    ): User {
        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => strtoupper($role).' '.Str::random(8),
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make($password),
            'role' => $role,
            'active' => $active,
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
            'first_name' => 'Adversarial',
            'last_name' => Str::random(8),
            'email' => $user?->email,
            'phone' => $phone,
            'client_category_id' => $this->category->id,
            'loyalty_points' => 0,
        ]);
    }

    private function passwordResetCode(
        User $user
    ): string {
        $user = $this->verifyEmail($user);

        return app(
            AuthenticationCodeService::class
        )->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            $user->email
        );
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
