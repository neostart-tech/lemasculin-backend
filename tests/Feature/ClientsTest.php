<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ReferralTier;
use App\Models\Service;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClientsTest extends TestCase
{
    use RefreshDatabase;

    private function visit(Client $c, string $amount = '5000', ?string $day = null, array $extra = []): Visit
    {
        return Visit::create(array_merge(['client_id' => $c->id, 'service_name' => 'Coupe', 'staff_name' => 'X', 'amount' => $amount, 'visited_on' => $day ?? now()->toDateString()], $extra));
    }

    public function test_rights(): void
    {
        $this->getJson('/api/admin/clients')->assertStatus(401);
        $this->as('client')->getJson('/api/admin/clients')->assertStatus(403);
    }

    public function test_create_phone_unique_and_validation(): void
    {
        $this->as('employee');
        $r = $this->postJson('/api/admin/clients', ['name' => 'Kofi', 'phone' => '+228 90 11 22 33', 'note' => 'allergie'])->assertCreated();
        $r->assertJsonPath('phone', '90112233')->assertJsonPath('visits_count', 0)->assertJsonPath('total_spent', null);
        $this->postJson('/api/admin/clients', ['name' => 'Autre', 'phone' => '90 11 22 33'])->assertStatus(422)->assertJsonStructure(['errors' => ['phone']]);
        $this->postJson('/api/admin/clients', ['name' => 'A', 'phone' => 'abc'])->assertStatus(422)->assertJsonStructure(['errors' => ['name', 'phone']]);
    }

    public function test_list_stats_filters_and_amounts_by_role(): void
    {
        $a = Client::create(['name' => 'Alpha', 'phone' => '90000001']);
        $b = Client::create(['name' => 'Bravo', 'phone' => '90000002']);
        $this->visit($a, '3000', '2026-01-01');
        $this->visit($b, '1000', '2026-02-01');
        $this->visit($b, '2500', '2026-03-01');

        $this->as('admin');
        $r = $this->getJson('/api/admin/clients?sort=visits')->assertOk();
        $r->assertJsonPath('data.0.name', 'Bravo')->assertJsonPath('data.0.total_spent', '3500')->assertJsonPath('data.0.last_visit_on', '2026-03-01')->assertJsonPath('meta.total', 2);
        $this->getJson('/api/admin/clients?visits_min=2')->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/clients?visits_max=1')->assertJsonPath('data.0.name', 'Alpha');
        $this->getJson('/api/admin/clients?search=0002')->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/clients?sort=spent')->assertJsonPath('data.0.name', 'Bravo');

        $this->as('employee');
        $this->getJson('/api/admin/clients?sort=visits')->assertJsonPath('data.0.name', 'Alpha')->assertJsonPath('data.0.total_spent', null);
    }

    public function test_referrer_rules_and_referral(): void
    {
        $a = Client::create(['name' => 'Alpha', 'phone' => '90000001']);
        $b = Client::create(['name' => 'Bravo', 'phone' => '90000002']);
        $this->as('employee');
        $this->patchJson("/api/admin/clients/{$b->id}", ['referrer_id' => $a->id])->assertOk()->assertJsonPath('referrer_id', $a->id);
        $this->patchJson("/api/admin/clients/{$a->id}", ['referrer_id' => $a->id])->assertStatus(422); // soi-même
        $this->patchJson("/api/admin/clients/{$a->id}", ['referrer_id' => $b->id])->assertStatus(422); // boucle
        $this->patchJson("/api/admin/clients/{$b->id}", ['staff_id' => 1])->assertStatus(403);

        // Déjà venu : seul le gérant change le parrain.
        $this->visit($b);
        $c = Client::create(['name' => 'Charlie', 'phone' => '90000003']);
        $this->patchJson("/api/admin/clients/{$b->id}", ['referrer_id' => $c->id])->assertStatus(403);
        $this->getJson("/api/admin/clients/{$b->id}/referral")->assertOk()->assertJsonPath('can_change_referrer', false)->assertJsonPath('referrer.name', 'Alpha');

        ReferralTier::create(['referrals_required' => 1, 'kind' => 'percent', 'value' => 10]);
        $this->getJson("/api/admin/clients/{$a->id}/referral")->assertJsonPath('counted', 1)->assertJsonPath('rewards.0.status', 'available')->assertJsonPath('referees.0.visits_count', 1);

        $this->as('admin');
        $this->patchJson("/api/admin/clients/{$b->id}", ['referrer_id' => null])->assertOk()->assertJsonPath('referrer_id', null);
    }

    public function test_tiers_admin_write_and_unique(): void
    {
        $this->as('employee');
        $this->getJson('/api/admin/referral-tiers')->assertOk();
        $this->postJson('/api/admin/referral-tiers', ['referrals_required' => 3, 'kind' => 'percent', 'value' => 10])->assertStatus(403);
        $this->as('admin');
        $id = $this->postJson('/api/admin/referral-tiers', ['referrals_required' => 3, 'kind' => 'percent', 'value' => 10])->assertCreated()->json('id');
        $this->postJson('/api/admin/referral-tiers', ['referrals_required' => 3, 'kind' => 'amount', 'value' => 500])->assertStatus(422)->assertJsonStructure(['errors' => ['referrals_required']]);
        $this->postJson('/api/admin/referral-tiers', ['referrals_required' => 4, 'kind' => 'percent', 'value' => 101])->assertStatus(422)->assertJsonStructure(['errors' => ['value']]);
        $this->putJson("/api/admin/referral-tiers/$id", ['referrals_required' => 3, 'kind' => 'amount', 'value' => 1000])->assertOk()->assertJsonPath('kind', 'amount');
        $this->getJson('/api/admin/referral-tiers')->assertJsonPath('data.0.value', 1000);
        $this->deleteJson("/api/admin/referral-tiers/$id")->assertNoContent();
    }

    public function test_public_club(): void
    {
        ReferralTier::create(['referrals_required' => 2, 'kind' => 'amount', 'value' => 1000]);
        $this->getJson('/api/public/club')->assertOk()->assertJsonPath('referral_tiers.0.value', 1000)->assertJsonStructure(['badges' => ['loyal_min_visits', 'vip_min_visits']]);
    }
}
