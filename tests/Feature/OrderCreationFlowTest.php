<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Gateway;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Salon;
use App\Models\StockItem;
use App\Models\User;
use App\Services\CashPayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class OrderCreationFlowTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;
    private User $user;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $this->user = $this->createUser(
            $this->salon,
            'client'
        );

        /*
         * Crée volontairement un client dont la clé primaire
         * correspond à users.id, mais qui n'est pas lié à
         * l'utilisateur connecté. Cela révèle toute confusion
         * entre users.id et clients.id.
         */
        $this->ensureUnrelatedClientAtUserId(
            $this->user
        );

        $this->client = $this->createClient(
            $this->salon,
            $this->user,
            'Owner'
        );

        $this->assertNotSame(
            $this->user->id,
            $this->client->id
        );

        Gateway::query()->create([
            'semoa_id' => 7,
            'reference' => 'TEST-CASHPAY-7',
            'libelle' => 'CashPay test gateway',
            'methode' => 'test',
            'psp' => 'CashPay',
            'logo_url' => null,
            'actif' => true,
        ]);

        Sanctum::actingAs($this->user);
    }

    public function test_creation_uses_linked_client_and_server_values(): void
    {
        $stock = $this->createStockItem(
            $this->salon,
            stock: 10,
            price: 1250
        );

        $this->bindSuccessfulCashPay(
            reference: 'REMOTE-'.Str::uuid(),
            billUrl: 'https://cashpay.example.test/bill/123'
        );

        $response = $this->submitOrder(
            $stock,
            quantity: 2
        );

        $response
            ->assertCreated()
            ->assertExactJson([
                'success' => true,
                'payment_url' => (
                    'https://cashpay.example.test/bill/123'
                ),
            ]);

        $order = Order::query()->latest()->firstOrFail();
        $payment = Payment::query()
            ->where('order_id', $order->id)
            ->firstOrFail();

        $item = OrderItem::query()
            ->where('order_id', $order->id)
            ->firstOrFail();

        $this->assertSame(
            (int) $this->salon->id,
            (int) $order->salon_id
        );
        $this->assertSame(
            (int) $this->user->id,
            (int) $order->user_id
        );
        $this->assertSame('2500.00', $order->total_price);
        $this->assertSame('pending', $order->status);

        $this->assertSame(
            (int) $this->client->id,
            (int) $payment->client_id
        );
        $this->assertSame('full', $payment->purpose);
        $this->assertSame('pending', $payment->status);
        $this->assertNull($payment->paid_at);
        $this->assertSame(
            'tmoney',
            $payment->payment_method
        );
        $this->assertSame(
            'cashpay',
            $payment->payment_provider
        );
        $this->assertStringStartsWith(
            'REMOTE-',
            $payment->transaction_id
        );

        $this->assertSame(
            (int) $stock->id,
            (int) $item->stock_item_id
        );
        $this->assertSame(2, (int) $item->quantity);
        $this->assertSame('1250.00', $item->unit_price);

        $stock->refresh();
        $this->assertSame(10, $stock->current_stock);
    }

    public function test_user_without_linked_client_is_rejected(): void
    {
        $otherUser = $this->createUser(
            $this->salon,
            'client'
        );

        /*
         * Crée explicitement un Client sans lien dont la clé primaire
         * correspond à users.id. Un contrôleur vulnérable utilisant
         * Client::find($user->id) pourrait alors sélectionner ce profil,
         * même si aucun Client n'est lié à l'utilisateur authentifié.
         */
        $this->ensureUnrelatedClientAtUserId(
            $otherUser
        );

        $this->assertDatabaseMissing(
            'clients',
            [
                'salon_id' => $this->salon->id,
                'user_id' => $otherUser->id,
            ]
        );

        Sanctum::actingAs($otherUser);

        $stock = $this->createStockItem(
            $this->salon,
            stock: 10,
            price: 1000
        );

        $this->bindCashPayNeverCalled();

        $this->submitOrder($stock)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['client']);
    }

    public function test_foreign_salon_article_is_rejected_before_provider(): void
    {
        $otherSalon = $this->createSalon(
            'Other Salon',
            'other-salon'
        );

        $foreignStock = $this->createStockItem(
            $otherSalon,
            stock: 10,
            price: 1000
        );

        $this->bindCashPayNeverCalled();

        $this->submitOrder($foreignStock)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'articles.0.article_id',
            ]);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_insufficient_stock_is_validation_error(): void
    {
        $stock = $this->createStockItem(
            $this->salon,
            stock: 1,
            price: 1000
        );

        $this->bindCashPayNeverCalled();

        $this->submitOrder(
            $stock,
            quantity: 2
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'articles.0.quantite',
            ]);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_provider_call_runs_outside_application_transaction(): void
    {
        $stock = $this->createStockItem(
            $this->salon,
            stock: 10,
            price: 1000
        );

        $baselineLevel = DB::transactionLevel();

        $mock = Mockery::mock(CashPayService::class);

        $mock->shouldReceive('createOrder')
            ->once()
            ->andReturnUsing(function (
                int $amount,
                string $phone,
                int $gatewayId
            ) use ($baselineLevel): array {
                $this->assertSame(
                    $baselineLevel,
                    DB::transactionLevel(),
                    'CashPay est appelé dans une transaction SQL.'
                );

                $this->assertSame(1000, $amount);
                $this->assertSame('+22890000000', $phone);
                $this->assertSame(7, $gatewayId);

                return [
                    'order_reference' => (
                        'REMOTE-'.Str::uuid()
                    ),
                    'bill_url' => (
                        'https://cashpay.example.test/bill/outside'
                    ),
                ];
            });

        $this->app->instance(
            CashPayService::class,
            $mock
        );

        $this->submitOrder($stock)
            ->assertCreated();
    }

    public function test_provider_failure_returns_generic_gateway_error(): void
    {
        $stock = $this->createStockItem(
            $this->salon,
            stock: 10,
            price: 1000
        );

        $mock = Mockery::mock(CashPayService::class);

        $mock->shouldReceive('createOrder')
            ->once()
            ->andThrow(
                new RuntimeException(
                    'provider-secret-token-123'
                )
            );

        $this->app->instance(
            CashPayService::class,
            $mock
        );

        $response = $this->submitOrder($stock);

        $response
            ->assertStatus(502)
            ->assertExactJson([
                'error' => (
                    'Initialisation du paiement impossible.'
                ),
            ]);

        $this->assertStringNotContainsString(
            'provider-secret-token-123',
            $response->getContent()
        );
    }

    public function test_malformed_provider_response_is_rejected(): void
    {
        $stock = $this->createStockItem(
            $this->salon,
            stock: 10,
            price: 1000
        );

        $mock = Mockery::mock(CashPayService::class);

        $mock->shouldReceive('createOrder')
            ->once()
            ->andReturn([
                'bill_url' => (
                    'https://cashpay.example.test/bill/malformed'
                ),
            ]);

        $this->app->instance(
            CashPayService::class,
            $mock
        );

        $this->submitOrder($stock)
            ->assertStatus(502)
            ->assertExactJson([
                'error' => (
                    'Réponse du prestataire de paiement invalide.'
                ),
            ]);
    }

    public function test_checkout_requires_payment_method(): void
    {
        $stock = $this->createStockItem(
            $this->salon,
            stock: 10,
            price: 1000
        );

        $cashPay = Mockery::mock(
            CashPayService::class
        );

        $cashPay->shouldNotReceive(
            'createOrder'
        );

        $this->app->instance(
            CashPayService::class,
            $cashPay
        );

        $payload = [
            'phone' => '+22890000000',
            'gateway_id' => 7,
            'payment_provider' => 'cashpay',
            'articles' => [
                [
                    'article_id' => $stock->id,
                    'quantite' => 1,
                ],
            ],
        ];

        $this->postJson('/api/commandes', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'payment_method',
            ]);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_checkout_requires_payment_provider(): void
    {
        $stock = $this->createStockItem(
            $this->salon,
            stock: 10,
            price: 1000
        );

        $cashPay = Mockery::mock(
            CashPayService::class
        );

        $cashPay->shouldNotReceive(
            'createOrder'
        );

        $this->app->instance(
            CashPayService::class,
            $cashPay
        );

        $payload = [
            'phone' => '+22890000000',
            'gateway_id' => 7,
            'payment_method' => 'tmoney',
            'articles' => [
                [
                    'article_id' => $stock->id,
                    'quantite' => 1,
                ],
            ],
        ];

        $this->postJson('/api/commandes', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'payment_provider',
            ]);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_checkout_rejects_unknown_cashpay_gateway(): void
    {
        $stock = $this->createStockItem(
            $this->salon,
            stock: 10,
            price: 1000
        );

        $this->bindCashPayNeverCalled();

        $this->submitOrder(
            $stock,
            gatewayId: 999999
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'gateway_id',
            ]);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_checkout_rejects_inactive_cashpay_gateway(): void
    {
        Gateway::query()
            ->where('semoa_id', 7)
            ->update([
                'actif' => false,
            ]);

        $stock = $this->createStockItem(
            $this->salon,
            stock: 10,
            price: 1000
        );

        $this->bindCashPayNeverCalled();

        $this->submitOrder(
            $stock,
            gatewayId: 7
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'gateway_id',
            ]);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_checkout_rejects_local_gateway_primary_key_when_it_is_not_remote_id(): void
    {
        $gateway = Gateway::query()
            ->where('semoa_id', 7)
            ->firstOrFail();

        $this->assertNotSame(
            7,
            (int) $gateway->id,
            'La fixture doit distinguer id local et semoa_id distant.'
        );

        $stock = $this->createStockItem(
            $this->salon,
            stock: 10,
            price: 1000
        );

        $this->bindCashPayNeverCalled();

        $this->submitOrder(
            $stock,
            gatewayId: (int) $gateway->id
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'gateway_id',
            ]);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_checkout_rejects_cash_because_remote_initialization_is_required(): void
    {
        $stock = $this->createStockItem(
            $this->salon,
            stock: 10,
            price: 1000
        );

        $cashPay = Mockery::mock(
            CashPayService::class
        );

        $cashPay->shouldNotReceive(
            'createOrder'
        );

        $this->app->instance(
            CashPayService::class,
            $cashPay
        );

        $this->submitOrder(
            $stock,
            paymentMethod: 'cash'
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'payment_method',
            ]);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_checkout_rejects_paygate_until_provider_is_implemented(): void
    {
        $stock = $this->createStockItem(
            $this->salon,
            stock: 10,
            price: 1000
        );

        $cashPay = Mockery::mock(
            CashPayService::class
        );

        $cashPay->shouldNotReceive(
            'createOrder'
        );

        $this->app->instance(
            CashPayService::class,
            $cashPay
        );

        $this->submitOrder(
            $stock,
            paymentProvider: 'paygate'
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'payment_provider',
            ]);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_flooz_cashpay_checkout_persists_canonical_channel(): void
    {
        $stock = $this->createStockItem(
            $this->salon,
            stock: 10,
            price: 1000
        );

        $this->bindSuccessfulCashPay(
            reference: 'FLOOZ-'.Str::uuid(),
            billUrl: 'https://cashpay.example.test/flooz'
        );

        $this->submitOrder(
            $stock,
            paymentMethod: 'flooz'
        )->assertCreated();

        $payment = Payment::query()
            ->latest()
            ->firstOrFail();

        $this->assertSame(
            'flooz',
            $payment->payment_method
        );

        $this->assertSame(
            'cashpay',
            $payment->payment_provider
        );
    }

    public function test_order_resource_uses_current_model_fields(): void
    {
        $stock = $this->createStockItem(
            $this->salon,
            stock: 10,
            price: 1250
        );

        $order = new Order();
        $order->id = (string) Str::uuid();
        $order->salon_id = $this->salon->id;
        $order->reference = 'RESOURCE-'.Str::uuid();
        $order->total_price = 2500;
        $order->status = 'pending';
        $order->user_id = $this->user->id;
        $order->save();

        $item = new OrderItem();
        $item->id = (string) Str::uuid();
        $item->order_id = $order->id;
        $item->stock_item_id = $stock->id;
        $item->quantity = 2;
        $item->unit_price = 1250;
        $item->save();

        Payment::query()->create([
            'salon_id' => $this->salon->id,
            'client_id' => $this->client->id,
            'reservation_id' => null,
            'order_id' => $order->id,
            'amount' => 2500,
            'purpose' => 'full',
            'payment_method' => 'Semoa',
            'status' => 'pending',
            'paid_at' => null,
            'transaction_id' => 'RESOURCE-'.Str::uuid(),
            'details' => [],
        ]);

        $response = $this->getJson('/api/commandes');

        $response
            ->assertOk()
            ->assertJsonPath(
                'data.0.id',
                $order->id
            )
            ->assertJsonPath(
                'data.0.prix_total',
                '2500.00'
            )
            ->assertJsonPath(
                'data.0.statut',
                'pending'
            )
            ->assertJsonCount(
                1,
                'data.0.detail_commandes'
            )
            ->assertJsonCount(
                1,
                'data.0.paiements'
            )
            ->assertJsonPath(
                'data.0.detail_commandes.0.stock_item_id',
                $stock->id
            )
            ->assertJsonPath(
                'data.0.paiements.0.commande_id',
                $order->id
            );
    }

    private function submitOrder(
        StockItem $stock,
        int $quantity = 1,
        string $paymentMethod = 'tmoney',
        string $paymentProvider = 'cashpay',
        int $gatewayId = 7
    ) {
        return $this->postJson('/api/commandes', [
            'phone' => '+22890000000',
            'gateway_id' => $gatewayId,
            'payment_method' => $paymentMethod,
            'payment_provider' => $paymentProvider,
            'articles' => [
                [
                    'article_id' => $stock->id,
                    'quantite' => $quantity,
                ],
            ],
        ]);
    }

    private function bindSuccessfulCashPay(
        string $reference,
        string $billUrl
    ): void {
        $mock = Mockery::mock(CashPayService::class);

        $mock->shouldReceive('createOrder')
            ->once()
            ->andReturn([
                'order_reference' => $reference,
                'bill_url' => $billUrl,
            ]);

        $this->app->instance(
            CashPayService::class,
            $mock
        );
    }

    private function bindCashPayNeverCalled(): void
    {
        $mock = Mockery::mock(CashPayService::class);

        $mock->shouldReceive('createOrder')
            ->never();

        $this->app->instance(
            CashPayService::class,
            $mock
        );
    }

    private function createStockItem(
        Salon $salon,
        int $stock,
        int $price
    ): StockItem {
        $item = new StockItem();
        $item->salon_id = $salon->id;
        $item->name = 'Order stock '.Str::random(8);
        $item->description = 'Order creation test';
        $item->sku = 'SKU-'.Str::upper(
            Str::random(14)
        );
        $item->current_stock = $stock;
        $item->min_stock = 3;
        $item->unit = 'pcs';
        $item->unit_price = $price;
        $item->is_active = true;
        $item->status = 'actif';
        $item->save();

        return $item;
    }

    private function createSalon(
        string $name,
        string $slug
    ): Salon {
        $salon = new Salon();
        $salon->name = $name;
        $salon->slug = $slug;
        $salon->domain = null;
        $salon->is_active = true;
        $salon->is_default = false;
        $salon->save();

        return $salon;
    }

    private function createUser(
        Salon $salon,
        string $role
    ): User {
        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => strtoupper($role).' '.Str::random(8),
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make('test-password'),
            'role' => $role,
        ]);
    }

    private function ensureUnrelatedClientAtUserId(
        User $user
    ): void {
        $existing = Client::query()
            ->find($user->id);

        if ($existing) {
            $this->assertNotSame(
                (int) $user->id,
                (int) ($existing->user_id ?? 0),
                'Le client de collision ne doit pas être lié '
                .'à l’utilisateur testé.'
            );

            return;
        }

        $category = ClientCategory::query()->firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );

        DB::table('clients')->insert([
            'id' => $user->id,
            'salon_id' => $this->salon->id,
            'user_id' => null,
            'first_name' => 'Unrelated',
            'last_name' => 'Order Creation',
            'email' => null,
            'phone' => 'TEST-'.Str::lower(
                Str::random(14)
            ),
            'birthday' => null,
            'gender' => null,
            'loyalty_points' => 0,
            'client_category_id' => $category->id,
            'preferences' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertDatabaseHas('clients', [
            'id' => $user->id,
            'user_id' => null,
            'salon_id' => $this->salon->id,
        ]);
    }

    private function createClient(
        Salon $salon,
        ?User $user,
        string $prefix
    ): Client {
        $category = ClientCategory::query()->firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );

        return Client::query()->create([
            'salon_id' => $salon->id,
            'user_id' => $user?->id,
            'first_name' => $prefix,
            'last_name' => 'Order Creation',
            'email' => $user?->email,
            'phone' => 'TEST-'.Str::lower(
                Str::random(14)
            ),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);
    }
}
