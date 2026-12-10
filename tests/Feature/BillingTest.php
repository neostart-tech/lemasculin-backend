<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BillingTest extends TestCase
{
    use RefreshDatabase;

    private function pack(array $extra = []): int
    {
        $s = Service::create(['name' => 'Coupe', 'slug' => 'coupe'.uniqid()]);

        return $this->postJson('/api/admin/packages', array_merge(['name' => 'Pack '.uniqid(), 'service_ids' => [$s->id], 'sessions' => 4, 'validity_days' => 30, 'price' => '20000', 'is_active' => true, 'show_on_site' => true], $extra))->assertCreated()->json('id');
    }

    public function test_packages_admin_only_and_public(): void
    {
        $this->as('employee')->getJson('/api/admin/packages')->assertStatus(403);
        $this->as('admin');
        $id = $this->pack(['name' => 'Mensuel']);
        $this->pack(['show_on_site' => false]);
        $this->pack(['is_active' => false, 'show_on_site' => false]);
        $this->postJson('/api/admin/packages', ['name' => 'mensuel', 'service_ids' => [1], 'sessions' => 1, 'validity_days' => 1])->assertStatus(422)->assertJsonStructure(['errors' => ['name']]);
        $this->postJson('/api/admin/packages', ['name' => 'Z', 'service_ids' => [], 'sessions' => 0, 'validity_days' => 0])->assertStatus(422)->assertJsonStructure(['errors' => ['service_ids', 'sessions', 'validity_days']]);
        $this->postJson('/api/admin/packages', ['name' => 'Z', 'service_ids' => [1], 'sessions' => 1, 'validity_days' => 1, 'price' => '-5'])->assertStatus(422)->assertJsonStructure(['errors' => ['price']]);
        $this->postJson('/api/admin/packages', ['name' => 'Inactif', 'service_ids' => [1], 'sessions' => 1, 'validity_days' => 1, 'is_active' => false, 'show_on_site' => true])->assertStatus(422)->assertJsonStructure(['errors' => ['show_on_site']]);

        $this->getJson('/api/admin/packages?availability=visible')->assertJsonPath('meta.total', 2);
        $this->getJson("/api/admin/packages/$id")->assertJsonPath('price', '20000')->assertJsonPath('services.0.name', 'Coupe');
        $this->getJson('/api/public/packages')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.services.0', 'Coupe')->assertJsonMissingPath('data.0.is_active');
        $this->patchJson("/api/admin/packages/$id", ['price' => ''])->assertOk()->assertJsonPath('price', null);
        $this->patchJson("/api/admin/packages/$id", ['is_active' => false])->assertOk()->assertJsonPath('show_on_site', false);

        $this->getJson('/api/public/packages')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_subscription_sale_rules_and_employee_view(): void
    {
        $this->as('admin');
        $pid = $this->pack();
        $c = Client::create(['name' => 'Kofi', 'phone' => '90000001']);
        $today = now()->toDateString();

        $r = $this->postJson('/api/admin/subscriptions', ['client_id' => $c->id, 'package_id' => $pid, 'starts_on' => '2026-12-01', 'amount' => '18000', 'note' => 'ok'])->assertCreated();
        $r->assertJsonPath('ends_on', '2026-12-30')->assertJsonPath('sessions_total', 4)->assertJsonPath('sessions_used', 0)->assertJsonPath('amount', '18000')->assertJsonPath('services.0.name', 'Coupe')->assertJsonPath('sold_on', $today);
        $sid = $r->json('id');

        $this->postJson('/api/admin/subscriptions', ['client_id' => $c->id, 'package_id' => $pid, 'starts_on' => now()->addDay()->toDateString(), 'amount' => '1'])->assertStatus(422)->assertJsonStructure(['errors' => ['starts_on']]);
        $this->postJson('/api/admin/subscriptions', ['client_id' => $c->id, 'package_id' => $pid, 'starts_on' => $today, 'amount' => '1,5'])->assertStatus(422)->assertJsonStructure(['errors' => ['amount']]);
        $this->postJson('/api/admin/packages/../x', [])->assertStatus(404);
        $inactive = $this->pack(['is_active' => false, 'show_on_site' => false]);
        $this->postJson('/api/admin/subscriptions', ['client_id' => $c->id, 'package_id' => $inactive, 'starts_on' => $today, 'amount' => '0'])->assertStatus(422)->assertJsonStructure(['errors' => ['package_id']]);

        $this->getJson('/api/admin/subscriptions')->assertJsonPath('meta.total_amount', '18000');
        $this->getJson('/api/admin/subscriptions?status=ended')->assertJsonPath('meta.total', 0);
        $this->getJson('/api/admin/subscriptions?search=Kofi&sold_from='.$today)->assertJsonPath('meta.total', 1);
        $this->patchJson("/api/admin/subscriptions/$sid", ['note' => 'maj'])->assertOk()->assertJsonPath('note', 'maj');

        $this->as('employee');
        $this->getJson('/api/admin/subscriptions')->assertStatus(403);
        $this->getJson("/api/admin/subscriptions/$sid")->assertStatus(403);
        $this->getJson("/api/admin/subscriptions?client_id={$c->id}")->assertOk()->assertJsonPath('data.0.amount', null)->assertJsonPath('meta.total_amount', null);

        $this->as('admin');
        $this->postJson("/api/admin/subscriptions/$sid/cancel")->assertOk()->assertJsonPath('cancelled_on', $today);
        $this->postJson("/api/admin/subscriptions/$sid/cancel")->assertStatus(409);
        $this->getJson('/api/admin/subscriptions?status=ended')->assertJsonPath('meta.total', 1);
        $this->as('employee');
        $this->getJson("/api/admin/subscriptions?client_id={$c->id}")->assertJsonCount(0, 'data');
    }

    private function inv(array $extra = []): array
    {
        return array_merge([
            'client_id' => null, 'client_name' => 'Kofi', 'client_phone' => '+228 90 11 22 33', 'issued_on' => '2026-12-05',
            'lines' => [['kind' => 'service', 'label' => 'Coupe', 'quantity' => 5, 'duration_minutes' => 30, 'unit_price' => 5000], ['kind' => 'product', 'label' => 'Pommade', 'quantity' => 2, 'duration_minutes' => null, 'unit_price' => 3000]],
            'discount' => 1000, 'note' => '', 'delivery' => null, 'visit_id' => null,
        ], $extra);
    }

    public function test_invoices_admin_only_numbering_total_payment_cancel(): void
    {
        $this->getJson('/api/admin/invoices')->assertStatus(401);
        $this->as('employee')->getJson('/api/admin/invoices')->assertStatus(403);
        $this->as('admin');

        $r = $this->postJson('/api/admin/invoices', $this->inv())->assertCreated();
        $r->assertJsonPath('number', 'FA-2026-0001')->assertJsonPath('total', 10000)->assertJsonPath('status', 'unpaid')->assertJsonPath('client_phone', '90112233')->assertJsonPath('lines.0.quantity', 1);
        $id = $r->json('id');
        $this->postJson('/api/admin/invoices', $this->inv())->assertJsonPath('number', 'FA-2026-0002');
        $this->postJson('/api/admin/invoices', $this->inv(['issued_on' => '2027-01-02']))->assertJsonPath('number', 'FA-2027-0001');

        $this->postJson('/api/admin/invoices', $this->inv(['discount' => 99999]))->assertStatus(422)->assertJsonStructure(['errors' => ['discount']]);
        $this->postJson('/api/admin/invoices', $this->inv(['lines' => [], 'client_name' => '']))->assertStatus(422)->assertJsonStructure(['errors' => ['lines', 'client_name']]);
        $this->postJson('/api/admin/invoices', $this->inv(['delivery' => ['address' => '', 'phone' => '1']]))->assertStatus(422)->assertJsonStructure(['errors' => ['delivery.address', 'delivery.phone']]);
        $this->postJson('/api/admin/invoices', $this->inv(['visit_id' => 999]))->assertStatus(422)->assertJsonStructure(['errors' => ['visit_id']]);

        $this->postJson("/api/admin/invoices/$id/payment", ['method' => 'bitcoin', 'paid_on' => '2026-12-05'])->assertStatus(422)->assertJsonStructure(['errors' => ['method']]);
        $this->postJson("/api/admin/invoices/$id/payment", ['method' => 'card', 'reference' => '4111 1111 1111 1111', 'paid_on' => '2026-12-05'])->assertStatus(422)->assertJsonStructure(['errors' => ['reference']]);
        $this->postJson("/api/admin/invoices/$id/payment", ['method' => 'mixx', 'reference' => 'TX42', 'paid_on' => '2026-12-05'])->assertOk()->assertJsonPath('status', 'paid')->assertJsonPath('paid_on', '2026-12-05');
        $this->postJson("/api/admin/invoices/$id/payment", ['method' => 'cash', 'paid_on' => '2026-12-05'])->assertStatus(409);
        $this->postJson("/api/admin/invoices/$id/cancel")->assertStatus(409);

        $other = $this->getJson('/api/admin/invoices?status=unpaid')->json('data.0.id');
        $this->postJson("/api/admin/invoices/$other/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $this->postJson("/api/admin/invoices/$other/payment", ['method' => 'cash', 'paid_on' => '2026-12-05'])->assertStatus(409);

        $this->getJson('/api/admin/invoices?search=FA-2027')->assertJsonPath('meta.total', 1);
        $this->getJson("/api/admin/invoices/$id")->assertOk()->assertJsonPath('payment_method', 'mixx');
    }

    public function test_invoice_linked_visit_only_once(): void
    {
        $this->as('admin');
        $c = Client::create(['name' => 'K', 'phone' => '90000001']);
        $v = Visit::create(['client_id' => $c->id, 'service_name' => 'C', 'staff_name' => 'x', 'amount' => 1, 'visited_on' => '2026-12-05']);
        $this->postJson('/api/admin/invoices', $this->inv(['visit_id' => $v->id, 'client_id' => $c->id]))->assertCreated()->assertJsonPath('visit_id', $v->id);
        $this->postJson('/api/admin/invoices', $this->inv(['visit_id' => $v->id]))->assertStatus(422);
    }

    public function test_accounts(): void
    {
        Mail::fake();
        $this->as('employee')->getJson('/api/admin/accounts')->assertStatus(403);
        $this->as('admin');
        $c = Client::create(['name' => 'Kofi', 'phone' => '90112233']);
        $acc = $this->makeUser('client', ['phone' => '90112233', 'email' => 'k@test.tg']);
        $this->makeUser('client', ['phone' => '90999999']);

        $this->getJson("/api/admin/clients/{$c->id}/accounts")->assertOk()->assertJsonPath('pending.0.id', $acc->id)->assertJsonCount(0, 'linked');
        $this->postJson("/api/admin/accounts/{$acc->id}/link", ['client_id' => $c->id])->assertOk()->assertJsonPath('client_name', 'Kofi');
        $this->postJson("/api/admin/accounts/{$acc->id}/link", ['client_id' => 9999])->assertStatus(404);
        $this->getJson("/api/admin/clients/{$c->id}/accounts")->assertJsonPath('linked.0.id', $acc->id)->assertJsonCount(0, 'pending');
        $this->getJson('/api/admin/accounts')->assertJsonCount(2, 'data');
        $this->deleteJson("/api/admin/accounts/{$acc->id}/link")->assertOk()->assertJsonPath('client_id', null);

        $r = $this->postJson("/api/admin/accounts/{$acc->id}/password-reset")->assertOk();
        $this->assertStringNotContainsString('token=', $r->getContent());
        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'k@test.tg']);

        $this->patchJson("/api/admin/accounts/{$acc->id}", ['active' => false])->assertOk()->assertJsonPath('active', false);
        $staff = $this->makeUser('employee');
        $this->patchJson("/api/admin/accounts/{$staff->id}", ['active' => false])->assertStatus(404); // jamais l'équipe
    }
}
