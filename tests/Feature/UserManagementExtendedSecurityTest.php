<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Salon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserManagementExtendedSecurityTest extends TestCase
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
            'settings' => [],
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

    public function test_user_routes_require_authentication(): void
    {
        $this->getForSalon(
            $this->leMasculin,
            '/api/users'
        )->assertUnauthorized();

        $this->postForSalon(
            $this->leMasculin,
            '/api/users',
            []
        )->assertUnauthorized();
    }

    public function test_staff_cannot_access_user_administration(): void
    {
        $staff = $this->user(
            $this->leMasculin,
            'staff'
        );

        Sanctum::actingAs($staff);

        $this->getForSalon(
            $this->leMasculin,
            '/api/users'
        )->assertForbidden();

        $this->postForSalon(
            $this->leMasculin,
            '/api/users',
            []
        )->assertForbidden();
    }

    public function test_client_cannot_access_user_administration(): void
    {
        $client = $this->user(
            $this->leMasculin,
            'client'
        );

        Sanctum::actingAs($client);

        $this->getForSalon(
            $this->leMasculin,
            '/api/users'
        )->assertForbidden();
    }

    public function test_index_is_scoped_to_salon_and_excludes_actor(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        $localStaff = $this->user(
            $this->leMasculin,
            'staff'
        );

        $foreignStaff = $this->user(
            $this->sabEsthetic,
            'staff'
        );

        Sanctum::actingAs($admin);

        $response = $this->getForSalon(
            $this->leMasculin,
            '/api/users'
        )->assertOk();

        $ids = collect($response->json())
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id);

        $this->assertTrue($ids->contains($localStaff->id));
        $this->assertFalse($ids->contains($admin->id));
        $this->assertFalse($ids->contains($foreignStaff->id));
    }

    public function test_admin_can_create_inactive_staff_account(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        Sanctum::actingAs($admin);

        $email = Str::uuid().'@example.test';

        $this->postForSalon(
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'Inactive Staff',
                'email' => $email,
                'role' => 'staff',
                'password' => 'inactive-staff-password',
                'password_confirmation' => (
                    'inactive-staff-password'
                ),
                'active' => false,
            ]
        )
            ->assertCreated()
            ->assertJsonPath('active', false)
            ->assertJsonMissingPath('password')
            ->assertJsonMissingPath('salon_id');

        $this->assertDatabaseHas('users', [
            'salon_id' => $this->leMasculin->id,
            'email' => $email,
            'role' => 'staff',
            'active' => false,
        ]);
    }

    public function test_manager_can_create_staff_and_client_accounts(): void
    {
        $manager = $this->user(
            $this->leMasculin,
            'manager'
        );

        Sanctum::actingAs($manager);

        foreach (['staff', 'client'] as $role) {
            $password = $role.'-creation-password';

            $this->postForSalon(
                $this->leMasculin,
                '/api/users',
                [
                    'name' => strtoupper($role).' Account',
                    'email' => Str::uuid().'@example.test',
                    'role' => $role,
                    'password' => $password,
                    'password_confirmation' => $password,
                ]
            )
                ->assertCreated()
                ->assertJsonPath('role', $role);
        }
    }

    public function test_manager_cannot_create_manager_account(): void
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
                'name' => 'Other Manager',
                'email' => Str::uuid().'@example.test',
                'role' => 'manager',
                'password' => 'other-manager-password',
                'password_confirmation' => (
                    'other-manager-password'
                ),
            ]
        )->assertForbidden();
    }

    public function test_manager_cannot_update_manager_account(): void
    {
        $actor = $this->user(
            $this->leMasculin,
            'manager'
        );

        $target = $this->user(
            $this->leMasculin,
            'manager'
        );

        Sanctum::actingAs($actor);

        $this->putForSalon(
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => 'Changed Manager',
                'email' => $target->email,
                'role' => 'manager',
            ]
        )->assertForbidden();

        $this->assertNotSame(
            'Changed Manager',
            $target->fresh()->name
        );
    }

    public function test_admin_update_without_password_preserves_hash(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        $target = $this->user(
            $this->leMasculin,
            'staff',
            'preserved-password'
        );

        $oldHash = $target->password;

        Sanctum::actingAs($admin);

        $this->putForSalon(
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => 'Renamed Staff',
                'email' => $target->email,
                'role' => 'staff',
            ]
        )
            ->assertOk()
            ->assertJsonPath('name', 'Renamed Staff');

        $this->assertSame(
            $oldHash,
            $target->fresh()->password
        );
    }

    public function test_admin_can_change_user_password(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        $target = $this->user(
            $this->leMasculin,
            'staff',
            'admin-change-old-password'
        );

        Sanctum::actingAs($admin);

        $this->putForSalon(
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => $target->name,
                'email' => $target->email,
                'role' => 'staff',
                'password' => 'admin-change-new-password',
                'password_confirmation' => (
                    'admin-change-new-password'
                ),
            ]
        )->assertOk();

        $this->assertTrue(
            Hash::check(
                'admin-change-new-password',
                $target->fresh()->password
            )
        );
    }

    public function test_admin_password_change_revokes_target_tokens(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        $target = $this->user(
            $this->leMasculin,
            'staff',
            'revoke-on-change-old'
        );

        $target->createToken('existing-device');

        Sanctum::actingAs($admin);

        $this->putForSalon(
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => $target->name,
                'email' => $target->email,
                'role' => 'staff',
                'password' => 'revoke-on-change-new',
                'password_confirmation' => (
                    'revoke-on-change-new'
                ),
            ]
        )->assertOk();

        $this->assertSame(
            0,
            $target->tokens()->count()
        );
    }

    public function test_deactivation_revokes_existing_tokens(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        $target = $this->user(
            $this->leMasculin,
            'staff'
        );

        $target->createToken('active-session');

        Sanctum::actingAs($admin);

        $this->putForSalon(
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => $target->name,
                'email' => $target->email,
                'role' => 'staff',
                'active' => false,
            ]
        )
            ->assertOk()
            ->assertJsonPath('active', false);

        $this->assertSame(
            0,
            $target->tokens()->count()
        );
    }

    public function test_inactive_user_existing_token_is_rejected(): void
    {
        $target = $this->user(
            $this->leMasculin,
            'staff',
            active: false
        );

        $plainToken = $target
            ->createToken('inactive-existing-token')
            ->plainTextToken;

        $this->withHeaders([
            'X-Salon-Slug' => $this->leMasculin->slug,
            'Authorization' => 'Bearer '.$plainToken,
        ])
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_admin_cannot_deactivate_own_account(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        Sanctum::actingAs($admin);

        $this->putForSalon(
            $this->leMasculin,
            "/api/users/{$admin->id}",
            [
                'name' => $admin->name,
                'email' => $admin->email,
                'role' => 'admin',
                'active' => false,
            ]
        )->assertForbidden();

        $this->assertTrue(
            $admin->fresh()->active
        );
    }

    public function test_admin_cannot_demote_own_account(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        Sanctum::actingAs($admin);

        $this->putForSalon(
            $this->leMasculin,
            "/api/users/{$admin->id}",
            [
                'name' => $admin->name,
                'email' => $admin->email,
                'role' => 'staff',
            ]
        )->assertForbidden();

        $this->assertSame(
            'admin',
            $admin->fresh()->role
        );
    }

    public function test_user_cannot_delete_own_account(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        Sanctum::actingAs($admin);

        $this->deleteForSalon(
            $this->leMasculin,
            "/api/users/{$admin->id}"
        )->assertForbidden();

        $this->assertDatabaseHas('users', [
            'id' => $admin->id,
        ]);
    }

    public function test_deleting_user_revokes_tokens_and_unlinks_client(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        $target = $this->user(
            $this->leMasculin,
            'client'
        );

        $client = $this->client(
            $this->leMasculin,
            $target
        );

        $target->createToken('deleted-device');

        Sanctum::actingAs($admin);

        $this->deleteForSalon(
            $this->leMasculin,
            "/api/users/{$target->id}"
        )->assertNoContent();

        $this->assertDatabaseMissing('users', [
            'id' => $target->id,
        ]);

        $this->assertDatabaseMissing(
            'personal_access_tokens',
            [
                'tokenable_type' => User::class,
                'tokenable_id' => $target->id,
            ]
        );

        $this->assertNull(
            $client->fresh()->user_id
        );
    }

    public function test_foreign_user_update_and_delete_are_hidden(): void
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

        $this->putForSalon(
            $this->leMasculin,
            "/api/users/{$foreign->id}",
            [
                'name' => $foreign->name,
                'email' => $foreign->email,
                'role' => 'staff',
            ]
        )->assertNotFound();

        $this->deleteForSalon(
            $this->leMasculin,
            "/api/users/{$foreign->id}"
        )->assertNotFound();

        $this->assertDatabaseHas('users', [
            'id' => $foreign->id,
            'salon_id' => $this->sabEsthetic->id,
        ]);
    }

    public function test_invalid_active_value_is_rejected(): void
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
                'name' => 'Invalid Active',
                'email' => Str::uuid().'@example.test',
                'role' => 'staff',
                'password' => 'invalid-active-password',
                'password_confirmation' => (
                    'invalid-active-password'
                ),
                'active' => 'not-a-boolean',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['active']);
    }

    public function test_duplicate_email_is_rejected_in_same_salon(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        $existing = $this->user(
            $this->leMasculin,
            'staff'
        );

        Sanctum::actingAs($admin);

        $this->postForSalon(
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'Duplicate Email',
                'email' => $existing->email,
                'role' => 'staff',
                'password' => 'duplicate-email-password',
                'password_confirmation' => (
                    'duplicate-email-password'
                ),
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_duplicate_email_is_allowed_in_other_salon(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        $existing = $this->user(
            $this->sabEsthetic,
            'staff'
        );

        Sanctum::actingAs($admin);

        $this->postForSalon(
            $this->leMasculin,
            '/api/users',
            [
                'name' => 'Cross Salon Email',
                'email' => $existing->email,
                'role' => 'staff',
                'password' => 'cross-salon-email-password',
                'password_confirmation' => (
                    'cross-salon-email-password'
                ),
            ]
        )
            ->assertCreated()
            ->assertJsonPath(
                'email',
                mb_strtolower($existing->email)
            );

        $this->assertDatabaseHas('users', [
            'salon_id' => $this->leMasculin->id,
            'email_normalized' => mb_strtolower(
                $existing->email
            ),
        ]);

        $this->assertDatabaseHas('users', [
            'salon_id' => $this->sabEsthetic->id,
            'email_normalized' => mb_strtolower(
                $existing->email
            ),
        ]);
    }

    public function test_creation_rejects_password_shorter_than_eight(): void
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
                'name' => 'Weak Password',
                'email' => Str::uuid().'@example.test',
                'role' => 'staff',
                'password' => '1234567',
                'password_confirmation' => '1234567',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_update_rejects_password_without_confirmation(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        $target = $this->user(
            $this->leMasculin,
            'staff',
            'unconfirmed-old-password'
        );

        Sanctum::actingAs($admin);

        $this->putForSalon(
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => $target->name,
                'email' => $target->email,
                'role' => 'staff',
                'password' => 'unconfirmed-new-password',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->assertTrue(
            Hash::check(
                'unconfirmed-old-password',
                $target->fresh()->password
            )
        );
    }

    public function test_admin_can_change_manager_to_staff(): void
    {
        $admin = $this->user(
            $this->leMasculin,
            'admin'
        );

        $target = $this->user(
            $this->leMasculin,
            'manager'
        );

        Sanctum::actingAs($admin);

        $this->putForSalon(
            $this->leMasculin,
            "/api/users/{$target->id}",
            [
                'name' => $target->name,
                'email' => $target->email,
                'role' => 'staff',
            ]
        )
            ->assertOk()
            ->assertJsonPath('role', 'staff');

        $this->assertSame(
            'staff',
            $target->fresh()->role
        );
    }

    public function test_user_responses_never_expose_password_or_salon(): void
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
            ->assertJsonMissingPath('password')
            ->assertJsonMissingPath('salon_id')
            ->assertJsonMissingPath('remember_token');

        $response = $this->getForSalon(
            $this->leMasculin,
            '/api/users'
        )->assertOk();

        foreach ($response->json() as $user) {
            $this->assertArrayNotHasKey('password', $user);
            $this->assertArrayNotHasKey('salon_id', $user);
            $this->assertArrayNotHasKey(
                'remember_token',
                $user
            );
        }
    }

    private function getForSalon(
        Salon $salon,
        string $uri
    ) {
        return $this
            ->withHeader('X-Salon-Slug', $salon->slug)
            ->getJson($uri);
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

    private function deleteForSalon(
        Salon $salon,
        string $uri
    ) {
        return $this
            ->withHeader('X-Salon-Slug', $salon->slug)
            ->deleteJson($uri);
    }

    private function user(
        Salon $salon,
        string $role,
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
        User $user
    ): Client {
        return Client::query()->create([
            'salon_id' => $salon->id,
            'user_id' => $user->id,
            'first_name' => 'Managed',
            'last_name' => Str::random(8),
            'email' => $user->email,
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'client_category_id' => $this->category->id,
            'loyalty_points' => 0,
        ]);
    }
}
