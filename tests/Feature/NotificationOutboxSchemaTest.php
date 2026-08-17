<?php

namespace Tests\Feature;

use App\Models\Salon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationOutboxSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_notification_outbox_schema_matches_transactional_contract(): void
    {
        $this->assertTrue(
            Schema::hasTable('notification_outbox'),
            'La table notification_outbox doit exister.'
        );

        $this->assertTrue(
            Schema::hasColumns(
                'notification_outbox',
                [
                    'id',
                    'salon_id',
                    'event_type',
                    'aggregate_type',
                    'aggregate_id',
                    'recipient_type',
                    'recipient_id',
                    'channel',
                    'destination',
                    'payload',
                    'deduplication_key',
                    'status',
                    'attempts',
                    'available_at',
                    'processing_at',
                    'sent_at',
                    'failed_at',
                    'last_error',
                    'created_at',
                    'updated_at',
                ]
            ),
            'Le schéma notification_outbox est incomplet.'
        );
    }

    public function test_outbox_defaults_are_safe_for_new_pending_delivery(): void
    {
        $this->requireSchema();

        $salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $id = DB::table('notification_outbox')
            ->insertGetId([
                'salon_id' => $salon->id,
                'event_type' => 'payment.received',
                'aggregate_type' => 'payment',
                'aggregate_id' => '123',
                'recipient_type' => 'client',
                'recipient_id' => '456',
                'channel' => 'email',
                'destination' => 'client@example.test',
                'payload' => json_encode(
                    [
                        'amount' => '5000.00',
                    ],
                    JSON_THROW_ON_ERROR
                ),
                'deduplication_key' => (
                    'schema-defaults-'.Str::uuid()
                ),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $row = DB::table('notification_outbox')
            ->where('id', $id)
            ->first();

        $this->assertNotNull($row);
        $this->assertSame('pending', $row->status);
        $this->assertSame(0, (int) $row->attempts);
        $this->assertNotNull($row->available_at);
        $this->assertNull($row->processing_at);
        $this->assertNull($row->sent_at);
        $this->assertNull($row->failed_at);
        $this->assertNull($row->last_error);
    }

    public function test_deduplication_key_is_unique(): void
    {
        $this->requireSchema();

        $salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $deduplicationKey = (
            'payment:42:customer:email'
        );

        $this->insertOutboxRow(
            (int) $salon->id,
            $deduplicationKey,
            'first@example.test'
        );

        $this->expectException(
            QueryException::class
        );

        $this->insertOutboxRow(
            (int) $salon->id,
            $deduplicationKey,
            'second@example.test'
        );
    }

    public function test_deleting_salon_cascades_only_its_outbox_rows(): void
    {
        $this->requireSchema();

        $firstSalon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $secondSalon = Salon::query()->create([
            'name' => 'Outbox Other Salon',
            'slug' => 'outbox-other-salon',
            'domain' => null,
            'is_default' => false,
            'is_active' => true,
        ]);

        $firstKey = 'outbox-first-'.Str::uuid();
        $secondKey = 'outbox-second-'.Str::uuid();

        $this->insertOutboxRow(
            (int) $firstSalon->id,
            $firstKey,
            'first@example.test'
        );

        $this->insertOutboxRow(
            (int) $secondSalon->id,
            $secondKey,
            'second@example.test'
        );

        $secondSalon->delete();

        $this->assertDatabaseHas(
            'notification_outbox',
            [
                'deduplication_key' => $firstKey,
            ]
        );

        $this->assertDatabaseMissing(
            'notification_outbox',
            [
                'deduplication_key' => $secondKey,
            ]
        );
    }

    public function test_outbox_does_not_require_live_recipient_or_aggregate_foreign_keys(): void
    {
        $this->requireSchema();

        $salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $key = 'snapshot-'.Str::uuid();

        $this->insertOutboxRow(
            (int) $salon->id,
            $key,
            'snapshot@example.test',
            recipientId: '999999999',
            aggregateId: 'aggregate-that-no-longer-exists'
        );

        $this->assertDatabaseHas(
            'notification_outbox',
            [
                'salon_id' => $salon->id,
                'deduplication_key' => $key,
                'destination' => 'snapshot@example.test',
            ]
        );
    }

    private function requireSchema(): void
    {
        $this->assertTrue(
            Schema::hasTable('notification_outbox'),
            'La table notification_outbox doit exister avant ce test.'
        );
    }

    private function insertOutboxRow(
        int $salonId,
        string $deduplicationKey,
        string $destination,
        string $recipientId = '1',
        string $aggregateId = '1'
    ): void {
        DB::table('notification_outbox')->insert([
            'salon_id' => $salonId,
            'event_type' => 'payment.received',
            'aggregate_type' => 'payment',
            'aggregate_id' => $aggregateId,
            'recipient_type' => 'client',
            'recipient_id' => $recipientId,
            'channel' => 'email',
            'destination' => $destination,
            'payload' => json_encode(
                [
                    'amount' => '5000.00',
                ],
                JSON_THROW_ON_ERROR
            ),
            'deduplication_key' => $deduplicationKey,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
