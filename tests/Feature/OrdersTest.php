<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\DeliveryZone;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['payments.fake.mode' => 'manual']);
    }

    private function product(array $a = []): Product
    {
        static $n = 0;
        $n++;

        return Product::create(array_merge(['name' => "Gel {$n}", 'sku' => "SKU{$n}", 'current_stock' => 10, 'unit_price' => 2500, 'is_active' => true], $a));
    }

    private function body(Product $p, array $extra = []): array
    {
        return array_merge(['lines' => [['product_id' => $p->id, 'quantity' => 2, 'unit_price' => 1]], 'reception' => 'pickup', 'payment_method' => 'mixx', 'idempotency_key' => 'k1'], $extra);
    }

    public function test_pickup_order_recalcule_prix_et_decremente_le_stock(): void
    {
        $this->as('client');
        $p = $this->product();
        $r = $this->postJson('/api/orders', $this->body($p))->assertCreated();
        $r->assertJsonPath('status', 'pending_payment')->assertJsonPath('subtotal', 5000)->assertJsonPath('total', 5000)
            ->assertJsonPath('delivery_fee', 0)->assertJsonPath('staff_id', null)->assertJsonPath('lines.0.unit_price', 2500);
        $this->assertMatchesRegularExpression('#^CO-\d{4}-0001$#', $r->json('number'));
        $this->assertStringContainsString('/api/dev/payments/FAKE-', $r->json('payment_url'));
        $this->assertSame(8, $p->refresh()->current_stock);
    }

    public function test_numeros_sequentiels(): void
    {
        $this->as('client');
        $p = $this->product();
        $a = $this->postJson('/api/orders', $this->body($p, ['idempotency_key' => 'a']))->json('number');
        $b = $this->postJson('/api/orders', $this->body($p, ['idempotency_key' => 'b']))->json('number');
        $this->assertSame(substr($a, 0, -4).'0002', $b);
    }

    public function test_idempotence(): void
    {
        $this->as('client');
        $p = $this->product();
        $a = $this->postJson('/api/orders', $this->body($p))->json('id');
        $this->postJson('/api/orders', $this->body($p))->assertOk()->assertJsonPath('id', $a);
        $this->assertSame(1, Order::count());
        $this->assertSame(8, $p->refresh()->current_stock);
    }

    public function test_stock_insuffisant_et_produit_inactif(): void
    {
        $this->as('client');
        $p = $this->product(['current_stock' => 1]);
        $this->postJson('/api/orders', $this->body($p))->assertStatus(422)->assertJsonValidationErrors('lines');
        $off = $this->product(['is_active' => false]);
        $this->postJson('/api/orders', $this->body($off, ['idempotency_key' => 'z']))->assertStatus(422);
        $this->assertSame(0, Order::count());
    }

    public function test_livraison_zone_adresse_et_creneau(): void
    {
        $user = $this->makeUser('client');
        \Laravel\Sanctum\Sanctum::actingAs($user);
        $zone = DeliveryZone::create(['name' => 'Centre', 'fee' => 1000, 'delay' => '24 h']);
        $addr = Address::create(['user_id' => $user->id, 'recipient' => 'Koffi', 'phone' => '90000000', 'city' => 'Lomé', 'district' => 'Tokoin', 'details' => 'Près pharmacie', 'is_default' => true]);
        $other = Address::create(['user_id' => $this->makeUser('client')->id, 'recipient' => 'X', 'phone' => '90000001', 'city' => 'Lomé', 'district' => 'Y', 'details' => 'z']);
        $p = $this->product();
        $day = now()->addDay()->toDateString();
        $b = $this->body($p, ['reception' => 'delivery', 'zone_id' => $zone->id, 'address_id' => $addr->id, 'delivery_date' => $day, 'delivery_time' => '10:00']);

        $this->postJson('/api/orders', array_merge($b, ['address_id' => $other->id, 'idempotency_key' => 'o']))->assertStatus(422)->assertJsonValidationErrors('address_id');
        $this->postJson('/api/orders', array_merge($b, ['delivery_date' => now()->subDay()->toDateString(), 'idempotency_key' => 'p']))->assertStatus(422)->assertJsonValidationErrors('delivery_date');
        $this->postJson('/api/orders', array_merge($b, ['zone_id' => null, 'idempotency_key' => 'q']))->assertStatus(422)->assertJsonValidationErrors('zone_id');

        $this->postJson('/api/orders', $b)->assertCreated()->assertJsonPath('delivery_fee', 1000)->assertJsonPath('total', 6000)
            ->assertJsonPath('zone_name', 'Centre')->assertJsonPath('delivery.address', 'Tokoin, Lomé — Près pharmacie')->assertJsonPath('delivery.time', '10:00');
    }

    public function test_validation_et_droits(): void
    {
        $this->postJson('/api/orders', [])->assertStatus(401);
        $this->as('client');
        $this->postJson('/api/orders', [])->assertStatus(422)->assertJsonValidationErrors(['lines', 'reception', 'payment_method']);
        $this->as('admin');
        $this->postJson('/api/orders', [])->assertStatus(403);
    }

    public function test_client_ne_voit_que_ses_commandes_et_annule(): void
    {
        $p = $this->product();
        $this->as('client');
        $id = $this->postJson('/api/orders', $this->body($p))->json('id');
        $this->getJson('/api/me/orders')->assertOk()->assertJsonCount(1);
        $this->postJson("/api/me/orders/{$id}/cancel")->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('payment_url', null);
        $this->assertSame(10, $p->refresh()->current_stock);
        $this->postJson("/api/me/orders/{$id}/cancel")->assertStatus(422);

        $this->as('client');
        $this->getJson("/api/me/orders/{$id}")->assertStatus(404);
        $this->postJson("/api/me/orders/{$id}/pay", ['payment_method' => 'moov'])->assertStatus(404);
    }

    public function test_gestion_admin_et_employe(): void
    {
        $p = $this->product();
        $client = $this->makeUser('client');
        \Laravel\Sanctum\Sanctum::actingAs($client);
        $id = $this->postJson('/api/orders', $this->body($p))->json('id');
        $order = Order::find($id);
        $emp = $this->makeUser('employee');
        $other = $this->makeUser('employee');

        $this->as('admin');
        $this->getJson('/api/admin/orders?status=paid')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/admin/orders?search='.$order->number)->assertOk()->assertJsonPath('meta.total', 1);
        $this->patchJson("/api/admin/orders/{$id}", ['staff_id' => $emp->id])->assertStatus(422); // pas encore payée
        $this->postJson("/api/admin/orders/{$id}/status", ['status' => 'ready'])->assertStatus(422);

        $order->forceFill(['status' => 'paid', 'paid_at' => now()])->save();
        $this->getJson('/api/admin/orders?assignment=unassigned')->assertJsonPath('meta.total', 1);
        $this->patchJson("/api/admin/orders/{$id}", ['staff_id' => $client->id])->assertStatus(422);
        $this->patchJson("/api/admin/orders/{$id}", ['staff_id' => $emp->id])->assertOk()->assertJsonPath('staff_id', $emp->id)->assertJsonPath('total', 5000);
        $this->getJson('/api/admin/orders?assignment=unassigned')->assertJsonPath('meta.total', 0);

        \Laravel\Sanctum\Sanctum::actingAs($other);
        $this->getJson("/api/admin/orders/{$id}")->assertStatus(403);
        $this->getJson('/api/admin/orders')->assertJsonPath('meta.total', 0);
        $this->patchJson("/api/admin/orders/{$id}", ['staff_id' => $other->id])->assertStatus(403);

        \Laravel\Sanctum\Sanctum::actingAs($emp);
        $this->getJson("/api/admin/orders/{$id}")->assertOk()->assertJsonPath('total', 0)->assertJsonPath('lines.0.unit_price', 0)->assertJsonPath('payment_method', null);
        $this->postJson("/api/admin/orders/{$id}/status", ['status' => 'cancelled'])->assertStatus(403);
        $this->postJson("/api/admin/orders/{$id}/status", ['status' => 'completed'])->assertStatus(422);
        $this->postJson("/api/admin/orders/{$id}/status", ['status' => 'ready'])->assertOk()->assertJsonPath('status', 'ready');
        $this->postJson("/api/admin/orders/{$id}/status", ['status' => 'completed'])->assertOk()->assertJsonPath('status', 'completed');

        $this->getJson('/api/admin/orders')->assertOk();
        $this->as('client');
        $this->getJson('/api/admin/orders')->assertStatus(403);
    }

    public function test_admin_annule_commande_non_payee_et_rend_le_stock(): void
    {
        $p = $this->product();
        $this->as('client');
        $id = $this->postJson('/api/orders', $this->body($p))->json('id');
        $this->as('admin');
        $this->postJson("/api/admin/orders/{$id}/status", ['status' => 'cancelled'])->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertSame(10, $p->refresh()->current_stock);
        $this->postJson('/api/admin/orders/99999/status', ['status' => 'ready'])->assertStatus(404);
    }
}
