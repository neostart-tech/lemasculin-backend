<?php

namespace Tests\Feature;

use App\Models\Salon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClientRoleOperationalAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_role_cannot_access_operational_mutations(): void
    {
        $salon = $this->defaultSalon();
        $user = $this->clientUser($salon);

        Sanctum::actingAs($user);

        $this
            ->getJson('/api/clients')
            ->assertForbidden();

        $this
            ->postJson(
                '/api/stock',
                []
            )
            ->assertForbidden();

        $this
            ->getJson('/api/referrals')
            ->assertForbidden();

        $this
            ->postJson(
                '/api/site/settings',
                []
            )
            ->assertForbidden();
    }

    public function test_client_role_keeps_required_read_only_catalog_access(): void
    {
        $salon = $this->defaultSalon();
        $user = $this->clientUser($salon);

        Sanctum::actingAs($user);

        $this
            ->getJson('/api/services')
            ->assertOk();

        $this
            ->getJson('/api/stock')
            ->assertOk();
    }

    private function defaultSalon(): Salon
    {
        return Salon::query()->updateOrCreate(
            [
                'slug' => 'le-masculin',
            ],
            [
                'name' => 'Le Masculin',
                'domain' => null,
                'is_default' => true,
                'is_active' => true,
                'settings' => [
                    'timezone' => 'Africa/Lome',
                ],
            ]
        );
    }

    private function clientUser(
        Salon $salon
    ): User {
        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Client '.Str::random(8),
            'email' => Str::uuid().'@example.test',
            'email_verified_at' => now(),
            'password' => Hash::make(
                'test-password'
            ),
            'role' => 'client',
            'active' => true,
        ]);
    }
}
