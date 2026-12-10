<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Subscription;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_rights_and_range(): void
    {
        $this->getJson('/api/admin/reports?from=2026-01-01&to=2026-01-02')->assertStatus(401);
        $this->as('employee')->getJson('/api/admin/reports?from=2026-01-01&to=2026-01-02')->assertStatus(403);
        $this->as('admin');
        $this->getJson('/api/admin/reports?from=nope&to=2026-01-02')->assertStatus(422)->assertJsonStructure(['errors' => ['from']]);
        $this->getJson('/api/admin/reports?from=2026-02-01&to=2026-01-02')->assertStatus(422);
        $this->getJson('/api/admin/reports?from=2026-01-01&to=2027-01-02')->assertStatus(422)->assertJsonStructure(['errors' => ['to']]); // 367 jours
        $this->getJson('/api/admin/reports?from=2026-01-01&to=2027-01-01')->assertOk(); // 366 jours
    }

    public function test_report_definitions(): void
    {
        $this->as('admin');
        $c1 = Client::create(['name' => 'A', 'phone' => '90000001']);
        $c2 = Client::create(['name' => 'B', 'phone' => '90000002']);
        $sub = Subscription::create(['client_id' => $c1->id, 'package_name' => 'Pack', 'sessions_total' => 5, 'sold_on' => '2026-03-02', 'starts_on' => '2026-03-02', 'ends_on' => '2026-04-01', 'amount' => 20000]);
        $v = fn ($c, $amt, $day, $svc, $staff, $extra = []) => Visit::create(array_merge(['client_id' => $c->id, 'service_name' => $svc, 'staff_id' => null, 'staff_name' => $staff, 'amount' => $amt, 'visited_on' => $day], $extra));
        $v($c1, 0, '2026-03-02', 'Coupe', 'Ama', ['subscription_id' => $sub->id]);
        $v($c1, 0, '2026-03-02', 'Barbe', 'Ama', ['subscription_id' => $sub->id]); // même venue : 1 séance
        $v($c2, 5000, '2026-03-03', 'Coupe', 'Kofi');
        $v($c2, 4000, '2026-04-30', 'Coupe', 'Kofi'); // hors période

        $o = fn ($status, $paid, $total) => Order::create(['number' => 'C'.uniqid(), 'status' => $status, 'total' => $total, 'paid_at' => $paid]);
        $paid = $o('paid', '2026-03-03 23:30:00', 7000);
        OrderLine::create(['order_id' => $paid->id, 'name' => 'Pommade', 'quantity' => 2, 'unit_price' => 3000]);
        $o('cancelled', '2026-03-03 10:00:00', 999);
        $o('pending_payment', null, 888);
        $o('completed', '2026-05-01 10:00:00', 777);

        $r = $this->getJson('/api/admin/reports?from=2026-03-01&to=2026-03-31')->assertOk();
        $r->assertJsonPath('visits_count', 3)->assertJsonPath('visits_amount', 5000)->assertJsonPath('subscription_sessions_count', 1)->assertJsonPath('clients_count', 2)
            ->assertJsonPath('subscriptions_sold_count', 1)->assertJsonPath('subscriptions_sold_amount', 20000)->assertJsonPath('orders_count', 1)->assertJsonPath('orders_amount', 7000)
            ->assertJsonPath('packages.0.name', 'Pack')->assertJsonPath('products.0.quantity', 2)->assertJsonPath('products.0.amount', 6000)
            ->assertJsonPath('staff.0.name', 'Kofi')->assertJsonPath('staff.1.visits_count', 2)->assertJsonPath('staff.1.clients_count', 1)->assertJsonPath('staff.1.days_count', 1)
            ->assertJsonPath('services.0.name', 'Coupe')->assertJsonPath('services.0.visits_count', 2);
        $days = collect($r->json('days'));
        $this->assertSame(['2026-03-02', '2026-03-03'], $days->pluck('date')->all());
        $this->assertSame(7000, $days->last()['orders_amount']);
        $this->assertSame(20000, $days->first()['subscriptions_amount']);
    }
}
