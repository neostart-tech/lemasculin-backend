<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Package;
use App\Models\ReferralTier;
use App\Models\Reservation;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VisitsTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;
    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = Client::create(['name' => 'Kofi', 'phone' => '90000001']);
        $this->service = Service::create(['name' => 'Coupe', 'slug' => 'coupe']);
    }

    private function body(array $extra = []): array
    {
        return array_merge(['client_id' => $this->client->id, 'service_id' => $this->service->id, 'staff_id' => 0, 'amount' => '5000', 'date' => now()->toDateString()], $extra);
    }

    private function sub(array $extra = []): Subscription
    {
        return Subscription::create(array_merge([
            'client_id' => $this->client->id, 'package_name' => 'Pack', 'services' => [['id' => $this->service->id, 'name' => 'Coupe']], 'sessions_total' => 2,
            'sold_on' => now()->toDateString(), 'starts_on' => now()->subDay()->toDateString(), 'ends_on' => now()->addDays(30)->toDateString(), 'amount' => 20000,
        ], $extra));
    }

    public function test_rights_and_validation(): void
    {
        $this->postJson('/api/admin/visits', [])->assertStatus(401);
        $this->as('client')->getJson('/api/admin/visits')->assertStatus(403);
        $this->as('employee');
        $this->postJson('/api/admin/visits', [])->assertStatus(422)->assertJsonStructure(['errors' => ['client_id', 'service_id', 'amount', 'date']]);
        $this->postJson('/api/admin/visits', $this->body(['amount' => '12,5']))->assertStatus(422)->assertJsonStructure(['errors' => ['amount']]);
        $this->postJson('/api/admin/visits', $this->body(['date' => now()->addDay()->toDateString()]))->assertStatus(422)->assertJsonStructure(['errors' => ['date']]);
    }

    public function test_employee_records_in_own_name_today_only_and_completes_reservation(): void
    {
        $emp = $this->makeUser('employee', ['name' => 'Ama']);
        Sanctum::actingAs($emp);
        $res = Reservation::create(['service_name' => 'Coupe', 'nom' => 'K', 'tel' => '9', 'scheduled_at' => now(), 'status' => 'confirmed']);
        $r = $this->postJson('/api/admin/visits', $this->body(['staff_id' => 999, 'reservation_id' => $res->id, 'payment_method' => 'cash']))->assertCreated();
        $r->assertJsonPath('staff_id', $emp->id)->assertJsonPath('staff_name', 'Ama')->assertJsonPath('amount', '5000')->assertJsonPath('client_name', 'Kofi');
        $this->assertSame('completed', $res->fresh()->status);
        $this->postJson('/api/admin/visits', $this->body(['date' => now()->subDay()->toDateString()]))->assertStatus(422)->assertJsonStructure(['errors' => ['date']]);

        // L'employé ne voit que les passages du jour, et ne peut pas supprimer.
        Visit::create(['client_id' => $this->client->id, 'service_name' => 'Old', 'staff_name' => 'x', 'amount' => 9000, 'visited_on' => now()->subDays(3)->toDateString()]);
        $this->getJson('/api/admin/visits?from=2000-01-01')->assertJsonPath('meta.total', 1);
        $this->deleteJson('/api/admin/visits/'.$r->json('id'))->assertStatus(403);
    }

    public function test_admin_list_total_amount_on_all_filtered_and_delete(): void
    {
        $this->as('admin');
        foreach ([1000, 2000, 3000] as $i => $a) {
            Visit::create(['client_id' => $this->client->id, 'service_name' => 'C', 'staff_name' => 'x', 'amount' => $a, 'visited_on' => "2026-01-0".($i + 1)]);
        }
        $r = $this->getJson('/api/admin/visits?per_page=2&from=2026-01-02')->assertOk();
        $r->assertJsonPath('meta.total', 2)->assertJsonPath('meta.total_amount', '5000')->assertJsonPath('data.0.visited_on', '2026-01-03');
        $r = $this->getJson('/api/admin/visits?per_page=1')->assertJsonPath('meta.total_amount', '6000')->assertJsonPath('meta.last_page', 3);
        $this->getJson('/api/admin/visits?order=asc')->assertJsonPath('data.0.visited_on', '2026-01-01');
        $id = Visit::first()->id;
        $this->deleteJson("/api/admin/visits/$id")->assertNoContent();
    }

    public function test_subscription_session_rules(): void
    {
        $admin = $this->makeUser('admin');
        Sanctum::actingAs($admin);
        $sub = $this->sub();
        $day = now()->toDateString();

        $this->postJson('/api/admin/visits', $this->body(['staff_id' => $admin->id, 'subscription_id' => $sub->id, 'amount' => '9999']))->assertCreated()->assertJsonPath('amount', '0')->assertJsonPath('subscription_id', $sub->id);
        // Même jour : même séance.
        $this->postJson('/api/admin/visits', $this->body(['staff_id' => $admin->id, 'subscription_id' => $sub->id]))->assertCreated();
        $this->assertSame(1, count(app(\App\Services\SubscriptionService::class)->usedOn($sub->id)));
        // Seconde séance un autre jour, puis plus rien.
        $d2 = now()->subDay()->toDateString();
        $this->postJson('/api/admin/visits', $this->body(['staff_id' => $admin->id, 'subscription_id' => $sub->id, 'date' => $d2]))->assertCreated();
        $d3 = now()->subDays(1)->toDateString();
        $this->postJson('/api/admin/visits', $this->body(['staff_id' => $admin->id, 'subscription_id' => $sub->id, 'date' => $d3]))->assertCreated(); // même jour que d2
        $sub2 = $this->sub(['sessions_total' => 1]);
        $this->postJson('/api/admin/visits', $this->body(['staff_id' => $admin->id, 'subscription_id' => $sub2->id]))->assertCreated();
        $this->postJson('/api/admin/visits', $this->body(['staff_id' => $admin->id, 'subscription_id' => $sub2->id, 'date' => $d2]))->assertStatus(422)->assertJsonStructure(['errors' => ['subscription_id']]);

        // Autre soin non couvert, abonnement annulé, hors validité, autre client.
        $other = Service::create(['name' => 'Barbe', 'slug' => 'barbe']);
        $this->postJson('/api/admin/visits', $this->body(['staff_id' => $admin->id, 'subscription_id' => $sub->id, 'service_id' => $other->id]))->assertStatus(422);
        $this->postJson('/api/admin/visits', $this->body(['staff_id' => $admin->id, 'subscription_id' => $this->sub(['cancelled_on' => $day])->id]))->assertStatus(422);
        $this->postJson('/api/admin/visits', $this->body(['staff_id' => $admin->id, 'subscription_id' => $this->sub()->id, 'date' => now()->subDays(10)->toDateString()]))->assertStatus(422);
        $c2 = Client::create(['name' => 'Z', 'phone' => '90000009']);
        $this->postJson('/api/admin/visits', $this->body(['staff_id' => $admin->id, 'subscription_id' => $sub->id, 'client_id' => $c2->id]))->assertStatus(422);
    }

    public function test_referral_discount_and_single_use(): void
    {
        $admin = $this->makeUser('admin');
        Sanctum::actingAs($admin);
        $tier = ReferralTier::create(['referrals_required' => 1, 'kind' => 'percent', 'value' => 10]);
        $ref = Client::create(['name' => 'Ref', 'phone' => '90000002', 'referrer_id' => $this->client->id]);

        // Parrainé jamais venu : palier verrouillé.
        $this->postJson('/api/admin/visits', $this->body(['staff_id' => $admin->id, 'referral_tier_id' => $tier->id]))->assertStatus(422)->assertJsonStructure(['errors' => ['referral_tier_id']]);
        Visit::create(['client_id' => $ref->id, 'service_name' => 'C', 'staff_name' => 'x', 'amount' => 1, 'visited_on' => now()->toDateString()]);

        $this->postJson('/api/admin/visits', $this->body(['staff_id' => $admin->id, 'referral_tier_id' => $tier->id, 'amount' => '0']))->assertStatus(422)->assertJsonStructure(['errors' => ['amount']]);
        $r = $this->postJson('/api/admin/visits', $this->body(['staff_id' => $admin->id, 'referral_tier_id' => $tier->id, 'amount' => '5000']))->assertCreated();
        $r->assertJsonPath('amount', '4500')->assertJsonPath('discount_amount', '500')->assertJsonPath('referral_tier_id', $tier->id);
        $this->postJson('/api/admin/visits', $this->body(['staff_id' => $admin->id, 'referral_tier_id' => $tier->id]))->assertStatus(422);
        $this->getJson("/api/admin/clients/{$this->client->id}/referral")->assertJsonPath('rewards.0.status', 'used');

        // Pas de cumul avec un abonnement.
        $ref2 = Client::create(['name' => 'Ref2', 'phone' => '90000003']);
        $sub = $this->sub(['client_id' => $ref2->id]);
        $this->postJson('/api/admin/visits', $this->body(['client_id' => $ref2->id, 'staff_id' => $admin->id, 'subscription_id' => $sub->id, 'referral_tier_id' => $tier->id]))->assertStatus(422);
    }
}
