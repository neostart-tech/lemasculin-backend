<?php

namespace Tests\Feature;

use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UsersTest extends TestCase
{
    use RefreshDatabase;

    public function test_rights(): void
    {
        $this->getJson('/api/admin/users')->assertStatus(401);
        $this->as('employee')->getJson('/api/admin/users')->assertStatus(403);
        $this->as('client')->getJson('/api/admin/users')->assertStatus(403);
    }

    public function test_crud_and_rules(): void
    {
        $admin = $this->makeUser('admin');
        $client = $this->makeUser('client');
        \Laravel\Sanctum\Sanctum::actingAs($admin);
        $svc = Service::create(['name' => 'Coupe', 'slug' => 'coupe']);

        $r = $this->postJson('/api/admin/users', ['name' => 'Kofi', 'email' => 'Kofi@Test.tg', 'role' => 'employee', 'job_title' => 'Coiffeur', 'service_ids' => [$svc->id], 'password' => 'secret123'])->assertCreated();
        $r->assertJsonPath('email', 'kofi@test.tg')->assertJsonPath('service_ids', [$svc->id]);
        $id = $r->json('id');

        $this->postJson('/api/admin/users', ['name' => 'X', 'email' => 'kofi@test.tg', 'role' => 'employee', 'password' => 'secret123'])->assertStatus(422)->assertJsonStructure(['errors' => ['email']]);
        $this->postJson('/api/admin/users', ['name' => 'Ama', 'email' => 'ama@test.tg', 'role' => 'employee'])->assertStatus(422)->assertJsonStructure(['errors' => ['password']]);

        $this->getJson('/api/admin/users')->assertOk()->assertJsonCount(2, 'data'); // jamais les clients
        $this->patchJson("/api/admin/users/$id", ['name' => 'Kofi B', 'password' => ''])->assertOk()->assertJsonPath('name', 'Kofi B');
        $this->patchJson("/api/admin/users/$id", ['password' => 'newpass123'])->assertOk();
        $this->patchJson("/api/admin/users/{$client->id}", ['name' => 'Z'])->assertStatus(404);

        // soi-même / dernier gérant
        $this->patchJson("/api/admin/users/{$admin->id}", ['role' => 'employee'])->assertStatus(422);
        $this->deleteJson("/api/admin/users/{$admin->id}")->assertStatus(422);
        $this->patchJson("/api/admin/users/{$admin->id}", ['active' => false])->assertStatus(422);
    }

    public function test_last_admin_cannot_be_removed_by_another_admin(): void
    {
        $a = $this->makeUser('admin');
        $b = $this->makeUser('admin', ['active' => true]);
        \Laravel\Sanctum\Sanctum::actingAs($a);
        $this->patchJson("/api/admin/users/{$b->id}", ['role' => 'employee'])->assertOk(); // a reste
        $this->deleteJson("/api/admin/users/{$b->id}")->assertNoContent();
        $this->assertDatabaseMissing('users', ['id' => $b->id]);
    }
}
