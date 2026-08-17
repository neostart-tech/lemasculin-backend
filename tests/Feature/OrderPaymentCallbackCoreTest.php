<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\NotificationOutbox;
use App\Models\Payment;
use App\Models\Salon;
use App\Models\StockItem;
use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrderPaymentCallbackCoreTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET =
        'order-callback-test-secret-32-bytes-minimum';

    private Salon $salon;
    private User $clientUser;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.cashpay.apikey' => self::SECRET,
        ]);

        Notification::fake();

        $this->salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $this->clientUser = $this->user(
            $this->salon,
            'client'
        );

        $this->client = $this->client(
            $this->salon,
            $this->clientUser,
            'Primary'
        );
    }

    public function test_paid_order_callback_settles_once(): void
    {
        [$order, $stock, $payment] =
            $this->orderScenario(
                stock: 10,
                quantity: 2
            );

        $this->paidCallback($payment)
            ->assertOk()
            ->assertExactJson(['success' => true]);

        $payment->refresh();
        $order->refresh();
        $stock->refresh();

        $this->assertSame('paid', $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame('paid', $order->status);
        $this->assertSame(8, $stock->current_stock);

        $this->paidCallback($payment)
            ->assertOk()
            ->assertExactJson(['success' => true]);

        $payment->refresh();
        $order->refresh();
        $stock->refresh();

        $this->assertSame('paid', $payment->status);
        $this->assertSame('paid', $order->status);
        $this->assertSame(8, $stock->current_stock);
    }

    public function test_failed_order_callback_keeps_stock(): void
    {
        [$order, $stock, $payment] =
            $this->orderScenario(
                stock: 10,
                quantity: 2
            );

        $this->sendCallback($payment, 'Failed')
            ->assertOk()
            ->assertExactJson(['success' => true]);

        $payment->refresh();
        $order->refresh();
        $stock->refresh();

        $this->assertSame('failed', $payment->status);
        $this->assertNull($payment->paid_at);
        $this->assertSame('pending', $order->status);
        $this->assertSame(10, $stock->current_stock);
    }

    public function test_order_payment_client_mismatch_is_rejected(): void
    {
        [$order, $stock, $payment] =
            $this->orderScenario(
                stock: 10,
                quantity: 2
            );

        $otherUser = $this->user(
            $this->salon,
            'client'
        );

        $otherClient = $this->client(
            $this->salon,
            $otherUser,
            'Other'
        );

        $payment->update([
            'client_id' => $otherClient->id,
        ]);

        $this->paidCallback($payment)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payment']);

        $payment->refresh();
        $order->refresh();
        $stock->refresh();

        $this->assertSame('pending', $payment->status);
        $this->assertNull($payment->paid_at);
        $this->assertSame('pending', $order->status);
        $this->assertSame(10, $stock->current_stock);
    }

    public function test_cross_salon_stock_item_is_rejected(): void
    {
        $otherSalon = $this->salon(
            'Other Salon',
            'other-salon'
        );

        [$order, , $payment] =
            $this->orderScenario(
                stock: 10,
                quantity: 2
            );

        $foreignStock = $this->stockItem(
            $otherSalon,
            10
        );

        OrderItem::query()
            ->where('order_id', $order->id)
            ->update([
                'stock_item_id' => $foreignStock->id,
            ]);

        $this->paidCallback($payment)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stock']);

        $payment->refresh();
        $order->refresh();
        $foreignStock->refresh();

        $this->assertSame('pending', $payment->status);
        $this->assertSame('pending', $order->status);
        $this->assertSame(
            10,
            $foreignStock->current_stock
        );
    }

    public function test_insufficient_stock_rolls_back(): void
    {
        [$order, $stock, $payment] =
            $this->orderScenario(
                stock: 1,
                quantity: 2
            );

        $this->paidCallback($payment)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stock']);

        $payment->refresh();
        $order->refresh();
        $stock->refresh();

        $this->assertSame('pending', $payment->status);
        $this->assertNull($payment->paid_at);
        $this->assertSame('pending', $order->status);
        $this->assertSame(1, $stock->current_stock);
    }

    public function test_notifications_wait_for_commit(): void
    {
        [, , $payment] = $this->orderScenario(
            stock: 1,
            quantity: 2
        );

        $this->paidCallback($payment)
            ->assertUnprocessable();

        Notification::assertNothingSent();
    }

    public function test_stale_full_order_payment_is_rejected(): void
    {
        [$order, $stock, $payment] =
            $this->orderScenario(
                stock: 10,
                quantity: 2
            );

        Payment::query()->create([
            'salon_id' => $this->salon->id,
            'client_id' => $this->client->id,
            'reservation_id' => null,
            'order_id' => $order->id,
            'amount' => 2000,
            'purpose' => 'full',
            'payment_method' => 'Semoa',
            'status' => 'paid',
            'paid_at' => now()->subMinute(),
            'transaction_id' => (
                'ALREADY-PAID-'.Str::uuid()
            ),
            'details' => [],
        ]);

        $this->paidCallback($payment)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount']);

        $payment->refresh();
        $order->refresh();
        $stock->refresh();

        $this->assertSame('pending', $payment->status);
        $this->assertNull($payment->paid_at);
        $this->assertSame('pending', $order->status);
        $this->assertSame(10, $stock->current_stock);
    }

    private function orderScenario(
        int $stock,
        int $quantity
    ): array {
        $order = new Order();
        $order->id = (string) Str::uuid();
        $order->salon_id = $this->salon->id;
        $order->reference = 'ORDER-'.Str::upper(
            Str::random(14)
        );
        $order->total_price = 2000;
        $order->status = 'pending';
        $order->user_id = $this->clientUser->id;
        $order->save();

        $stockItem = $this->stockItem(
            $this->salon,
            $stock
        );

        $item = new OrderItem();
        $item->id = (string) Str::uuid();
        $item->order_id = $order->id;
        $item->stock_item_id = $stockItem->id;
        $item->quantity = $quantity;
        $item->unit_price = 1000;
        $item->save();

        $payment = Payment::query()->create([
            'salon_id' => $this->salon->id,
            'client_id' => $this->client->id,
            'reservation_id' => null,
            'order_id' => $order->id,
            'amount' => 2000,
            'purpose' => 'full',
            'payment_method' => 'Semoa',
            'status' => 'pending',
            'paid_at' => null,
            'transaction_id' => (
                'ORDER-CALLBACK-'.Str::uuid()
            ),
            'details' => [],
        ]);

        return [$order, $stockItem, $payment];
    }

    public function test_paid_order_creates_customer_email_outbox(): void
    {
        [$order, $stock, $payment] =
            $this->orderScenario(
                stock: 10,
                quantity: 2
            );

        $this->paidCallback($payment)
            ->assertOk();

        $entry = NotificationOutbox::query()
            ->where('aggregate_type', 'order')
            ->where('aggregate_id', (string) $order->id)
            ->where('channel', 'email')
            ->firstOrFail();

        $this->assertSame(
            (int) $this->salon->id,
            (int) $entry->salon_id
        );
        $this->assertSame(
            'order.paid',
            $entry->event_type
        );
        $this->assertSame(
            'user',
            $entry->recipient_type
        );
        $this->assertSame(
            (string) $this->clientUser->id,
            $entry->recipient_id
        );
        $this->assertSame(
            $this->clientUser->email_normalized,
            $entry->destination
        );
        $this->assertSame(
            "order:{$order->id}:customer:email",
            $entry->deduplication_key
        );

        $this->assertSame(
            (string) $order->id,
            (string) data_get(
                $entry->payload,
                'order_id'
            )
        );
        $this->assertSame(
            (string) $payment->id,
            (string) data_get(
                $entry->payload,
                'payment_id'
            )
        );
        $this->assertSame(
            $order->reference,
            data_get(
                $entry->payload,
                'reference'
            )
        );
        $this->assertSame(
            '2000.00',
            (string) data_get(
                $entry->payload,
                'total_price'
            )
        );

        $stock->refresh();
        $this->assertSame(8, $stock->current_stock);
    }

    public function test_paid_order_creates_whatsapp_outbox_when_user_has_phone(): void
    {
        $this->clientUser->phone = '+22890123456';
        $this->clientUser->save();

        [$order, $stock, $payment] =
            $this->orderScenario(
                stock: 10,
                quantity: 1
            );

        $this->paidCallback($payment)
            ->assertOk();

        $entries = NotificationOutbox::query()
            ->where('aggregate_type', 'order')
            ->where('aggregate_id', (string) $order->id)
            ->get();

        $this->assertCount(2, $entries);

        $whatsapp = $entries->firstWhere(
            'channel',
            'whatsapp'
        );

        $this->assertNotNull($whatsapp);
        $this->assertSame(
            '+22890123456',
            $whatsapp->destination
        );
        $this->assertSame(
            "order:{$order->id}:customer:whatsapp",
            $whatsapp->deduplication_key
        );

        $stock->refresh();
        $this->assertSame(9, $stock->current_stock);
    }

    public function test_paid_order_callback_replay_does_not_duplicate_outbox(): void
    {
        [$order, $stock, $payment] =
            $this->orderScenario(
                stock: 10,
                quantity: 1
            );

        $this->paidCallback($payment)
            ->assertOk();

        $this->paidCallback($payment->fresh())
            ->assertOk();

        $this->assertSame(
            1,
            NotificationOutbox::query()
                ->where('aggregate_type', 'order')
                ->where(
                    'aggregate_id',
                    (string) $order->id
                )
                ->where('channel', 'email')
                ->count()
        );

        $stock->refresh();
        $this->assertSame(9, $stock->current_stock);
    }

    public function test_failed_order_callback_creates_no_customer_outbox(): void
    {
        [$order, $stock, $payment] =
            $this->orderScenario(
                stock: 10,
                quantity: 1
            );

        $this->sendCallback(
            $payment,
            'Failed'
        )->assertOk();

        $this->assertSame(
            0,
            NotificationOutbox::query()
                ->where('aggregate_type', 'order')
                ->where(
                    'aggregate_id',
                    (string) $order->id
                )
                ->count()
        );

        $stock->refresh();
        $this->assertSame(10, $stock->current_stock);
    }

    public function test_outbox_failure_rolls_back_order_payment_stock_and_order_atomically(): void
    {
        [$order, $stock, $payment] =
            $this->orderScenario(
                stock: 10,
                quantity: 2
            );

        $writer = \Mockery::mock(
            \App\Services\Notifications\BusinessNotificationOutboxWriter::class
        );

        $writer
            ->shouldReceive('recordOrderPaid')
            ->once()
            ->andThrow(
                new \RuntimeException(
                    'forced order outbox failure'
                )
            );

        app()->instance(
            \App\Services\Notifications\BusinessNotificationOutboxWriter::class,
            $writer
        );

        try {
            app(
                \App\Services\OrderPaymentSettlementService::class
            )->markPaid($payment);

            $this->fail(
                'Le settlement commande devait échouer.'
            );
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'forced order outbox failure',
                $exception->getMessage()
            );
        }

        $payment->refresh();
        $order->refresh();
        $stock->refresh();

        $this->assertSame(
            'pending',
            $payment->status
        );
        $this->assertNull(
            $payment->paid_at
        );
        $this->assertSame(
            'pending',
            $order->status
        );
        $this->assertSame(
            10,
            $stock->current_stock
        );
        $this->assertSame(
            0,
            NotificationOutbox::query()
                ->where(
                    'aggregate_type',
                    'order'
                )
                ->where(
                    'aggregate_id',
                    (string) $order->id
                )
                ->count()
        );
    }

    public function test_paid_order_customer_confirmation_is_not_sent_directly_from_callback(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        [$order, $stock, $payment] =
            $this->orderScenario(
                stock: 10,
                quantity: 1
            );

        $this->paidCallback($payment)
            ->assertOk();

        $this->assertDatabaseHas(
            'notification_outbox',
            [
                'aggregate_type' => 'order',
                'aggregate_id' => (string) $order->id,
                'channel' => 'email',
                'status' => 'pending',
            ]
        );

        \Illuminate\Support\Facades\Notification::assertNotSentTo(
            $this->clientUser,
            \App\Notifications\CommandeTermineeNotification::class
        );

        $stock->refresh();

        $this->assertSame(
            9,
            $stock->current_stock
        );
    }

    private function paidCallback(Payment $payment)
    {
        return $this->sendCallback($payment, 'Paid');
    }

    private function sendCallback(
        Payment $payment,
        string $state
    ) {
        return $this->postJson(
            '/api/paiements/callback',
            [
                'token' => JWT::encode(
                    [
                        'order_reference' => (
                            $payment->transaction_id
                        ),
                        'amount' => $payment->amount,
                        'state' => $state,
                    ],
                    self::SECRET,
                    'HS256'
                ),
            ]
        );
    }

    private function stockItem(
        Salon $salon,
        int $stock
    ): StockItem {
        $item = new StockItem();
        $item->salon_id = $salon->id;
        $item->name = 'Callback stock '.Str::random(8);
        $item->description = 'Order callback stock';
        $item->sku = 'SKU-'.Str::upper(
            Str::random(14)
        );
        $item->current_stock = $stock;
        $item->min_stock = 3;
        $item->unit = 'pcs';
        $item->unit_price = 1000;
        $item->is_active = true;
        $item->status = 'actif';
        $item->save();

        return $item;
    }

    private function salon(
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

    private function user(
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

    private function client(
        Salon $salon,
        User $user,
        string $prefix
    ): Client {
        $category = ClientCategory::query()->firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients reguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );

        return Client::query()->create([
            'salon_id' => $salon->id,
            'user_id' => $user->id,
            'first_name' => $prefix,
            'last_name' => 'Order Callback',
            'email' => $user->email,
            'phone' => 'TEST-'.Str::lower(
                Str::random(14)
            ),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);
    }
}
