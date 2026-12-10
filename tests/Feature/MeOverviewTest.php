<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MeOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_overview_without_linked_client(): void
    {
        $this->as('client')->getJson('/api/me/overview')->assertOk()
            ->assertJsonPath('visits_count', 0)->assertJsonPath('referral', null)->assertJsonPath('subscriptions', []);
    }

    public function test_staff_cannot_use_overview_and_anonymous_is_401(): void
    {
        $this->getJson('/api/me/overview')->assertStatus(401);
        $this->as('employee')->getJson('/api/me/overview')->assertStatus(403);
    }

    public function test_invoice_only_for_owner(): void
    {
        $mine = Client::create(['name' => 'A', 'phone' => '90000001']);
        $other = Client::create(['name' => 'B', 'phone' => '90000002']);
        $mk = fn ($c) => Invoice::create(['number' => 'FA-2026-000'.$c->id, 'issued_on' => '2026-01-01', 'client_id' => $c->id, 'lines' => [], 'total' => 1000, 'status' => 'unpaid']);
        $i1 = $mk($mine);
        $i2 = $mk($other);
        $this->as('client', ['client_id' => $mine->id]);
        $this->getJson("/api/me/invoices/{$i1->id}")->assertOk()->assertJsonPath('number', $i1->number);
        $this->getJson("/api/me/invoices/{$i2->id}")->assertStatus(404);
        $this->getJson('/api/me/overview')->assertOk()->assertJsonCount(1, 'invoices');
    }
}
