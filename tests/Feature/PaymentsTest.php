<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Payments\FakeProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentsTest extends TestCase
{
    use RefreshDatabase;

    private function placed(string $mode = 'manual'): array
    {
        config(['payments.fake.mode' => $mode]);
        $p = Product::create(['name' => 'Gel', 'sku' => 'G'.uniqid(), 'current_stock' => 10, 'unit_price' => 3000, 'is_active' => true]);
        $this->as('client');
        $r = $this->postJson('/api/orders', ['lines' => [['product_id' => $p->id, 'quantity' => 1]], 'reception' => 'pickup', 'payment_method' => 'card', 'idempotency_key' => uniqid()])->assertCreated();

        return [$p, $r->json(), Payment::where('order_id', $r->json('id'))->latest('id')->first()];
    }

    private function hook(array $payload, ?string $sig = null)
    {
        $body = json_encode($payload);

        return $this->call('POST', '/api/webhooks/payments/fake', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => $sig ?? FakeProvider::sign($body)], $body);
    }

    public function test_webhook_sans_signature_valide_est_refuse(): void
    {
        [, $o, $pay] = $this->placed();
        $this->hook(['reference' => $pay->reference, 'status' => 'succeeded'], 'bad')->assertStatus(401);
        $this->postJson('/api/webhooks/payments/fake', ['reference' => $pay->reference, 'status' => 'succeeded'])->assertStatus(401);
        $this->postJson('/api/webhooks/payments/inconnu', [])->assertStatus(404);
        $this->assertSame('pending_payment', Order::find($o['id'])->status);
    }

    public function test_succes_idempotent_et_sans_regression(): void
    {
        [$p, $o, $pay] = $this->placed();
        $this->hook(['reference' => $pay->reference, 'status' => 'succeeded', 'amount' => 3000])->assertOk()->assertJsonPath('status', 'applied');
        $order = Order::find($o['id']);
        $this->assertSame('paid', $order->status);
        $this->assertNotNull($order->paid_at);
        $this->hook(['reference' => $pay->reference, 'status' => 'succeeded'])->assertOk()->assertJsonPath('status', 'ignored');
        $this->hook(['reference' => $pay->reference, 'status' => 'failed'])->assertOk()->assertJsonPath('status', 'ignored');
        $this->assertSame('paid', $order->refresh()->status);
        $this->assertSame(9, $p->refresh()->current_stock);
        $this->getJson('/api/me/orders/'.$o['id'])->assertJsonPath('status', 'paid')->assertJsonPath('payment_url', null);
    }

    public function test_montant_different_refuse(): void
    {
        [, $o, $pay] = $this->placed();
        $this->hook(['reference' => $pay->reference, 'status' => 'succeeded', 'amount' => 1])->assertStatus(422);
        $this->assertSame('pending_payment', Order::find($o['id'])->status);
    }

    public function test_echec_rend_le_stock_puis_nouveau_paiement(): void
    {
        [$p, $o, $pay] = $this->placed();
        $this->hook(['reference' => $pay->reference, 'status' => 'failed'])->assertOk();
        $this->assertSame('payment_failed', Order::find($o['id'])->status);
        $this->assertSame(10, $p->refresh()->current_stock);

        $r = $this->postJson('/api/me/orders/'.$o['id'].'/pay', ['payment_method' => 'moov'])->assertOk();
        $r->assertJsonPath('status', 'pending_payment')->assertJsonPath('payment_method', 'moov');
        $this->assertNotNull($r->json('payment_url'));
        $this->assertSame(9, $p->refresh()->current_stock);
        $new = Payment::where('order_id', $o['id'])->latest('id')->first();
        $this->hook(['reference' => $new->reference, 'status' => 'succeeded'])->assertOk();
        $this->assertSame('paid', Order::find($o['id'])->status);
        $this->postJson('/api/me/orders/'.$o['id'].'/pay', ['payment_method' => 'moov'])->assertStatus(422);
    }

    public function test_modes_success_et_failure_immediats(): void
    {
        [, $o] = $this->placed('success');
        $this->assertSame('paid', $o['status']);
        [$p, $o2] = $this->placed('failure');
        $this->assertSame('payment_failed', $o2['status']);
        $this->assertSame(10, $p->refresh()->current_stock);
    }

    public function test_page_de_simulation_et_commande_artisan(): void
    {
        config(['payments.fake_pages' => true]);
        [, $o, $pay] = $this->placed();
        $this->get('/api/dev/payments/'.$pay->reference)->assertOk()->assertSee('Payer', false);
        $this->post('/api/dev/payments/'.$pay->reference, ['outcome' => 'success'])->assertRedirect();
        $this->assertSame('paid', Order::find($o['id'])->status);

        [, $o2, $pay2] = $this->placed();
        $this->artisan('payments:fake', ['reference' => $pay2->reference, 'outcome' => 'failure'])->assertSuccessful();
        $this->assertSame('payment_failed', Order::find($o2['id'])->status);
        $this->artisan('payments:fake', ['reference' => 'nope', 'outcome' => 'success'])->assertFailed();

        config(['payments.fake_pages' => false]);
        $this->get('/api/dev/payments/'.$pay->reference)->assertStatus(404);
    }
}
