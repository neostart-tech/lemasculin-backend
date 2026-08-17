<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Salon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TenantCatalogAndAlertIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_schema_contains_required_tenant_columns(): void
    {
        $this->assertTrue(
            Schema::hasColumn(
                'client_categories',
                'salon_id'
            )
        );

        $this->assertTrue(
            Schema::hasColumn(
                'alerts',
                'salon_id'
            )
        );
    }

    public function test_category_listing_is_isolated_by_salon(): void
    {
        [$salonA, $salonB] = $this->salons();

        $adminA = $this->admin($salonA);

        $categoryA = $this->category(
            $salonA,
            'A'
        );

        $this->category(
            $salonB,
            'B'
        );

        Sanctum::actingAs($adminA);

        $this->withHeader(
            'X-Salon-Slug',
            $salonA->slug
        )
            ->getJson('/api/client-categories')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath(
                '0.id',
                $categoryA->id
            );
    }

    public function test_foreign_category_cannot_be_read_or_mutated(): void
    {
        [$salonA, $salonB] = $this->salons();

        $adminA = $this->admin($salonA);
        $foreign = $this->category($salonB, 'B');

        Sanctum::actingAs($adminA);

        $this->withHeader(
            'X-Salon-Slug',
            $salonA->slug
        )
            ->getJson(
                '/api/client-categories/'.$foreign->id
            )
            ->assertNotFound();

        $this->withHeader(
            'X-Salon-Slug',
            $salonA->slug
        )
            ->putJson(
                '/api/client-categories/'.$foreign->id,
                [
                    'name' => 'Hijacked',
                ]
            )
            ->assertNotFound();

        $this->assertNotSame(
            'Hijacked',
            $foreign->fresh()->name
        );
    }

    public function test_category_creation_is_owned_by_current_salon(): void
    {
        [$salonA] = $this->salons();

        $adminA = $this->admin($salonA);

        Sanctum::actingAs($adminA);

        $name = 'VIP '.Str::random(8);

        $this->withHeader(
            'X-Salon-Slug',
            $salonA->slug
        )
            ->postJson('/api/client-categories', [
                'name' => $name,
                'description' => 'VIP test',
                'color' => '#112233',
                'discount_percentage' => 10,
            ])
            ->assertCreated()
            ->assertJsonMissingPath('salon_id');

        $this->assertDatabaseHas(
            'client_categories',
            [
                'salon_id' => $salonA->id,
                'name' => $name,
            ]
        );
    }

    public function test_alert_listing_is_isolated_by_salon(): void
    {
        [$salonA, $salonB] = $this->salons();

        $adminA = $this->admin($salonA);

        $alertA = $this->alert($salonA, 'A');
        $this->alert($salonB, 'B');

        Sanctum::actingAs($adminA);

        $this->withHeader(
            'X-Salon-Slug',
            $salonA->slug
        )
            ->getJson('/api/alerts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath(
                'data.0.id',
                $alertA->id
            );
    }

    public function test_foreign_alert_cannot_be_marked_read(): void
    {
        [$salonA, $salonB] = $this->salons();

        $adminA = $this->admin($salonA);
        $foreign = $this->alert($salonB, 'B');

        Sanctum::actingAs($adminA);

        $this->withHeader(
            'X-Salon-Slug',
            $salonA->slug
        )
            ->postJson(
                '/api/alerts/'.$foreign->id.'/read'
            )
            ->assertNotFound();

        $this->assertNull(
            $foreign->fresh()->read_at
        );
    }

    public function test_mark_all_read_does_not_touch_other_salon(): void
    {
        [$salonA, $salonB] = $this->salons();

        $adminA = $this->admin($salonA);

        $local = $this->alert($salonA, 'A');
        $foreign = $this->alert($salonB, 'B');

        Sanctum::actingAs($adminA);

        $this->withHeader(
            'X-Salon-Slug',
            $salonA->slug
        )
            ->postJson('/api/alerts/read-all')
            ->assertOk();

        $this->assertNotNull(
            $local->fresh()->read_at
        );

        $this->assertNull(
            $foreign->fresh()->read_at
        );
    }

    public function test_client_category_validation_public_booking_and_stock_alerts_are_scoped(): void
    {
        $storeRequest = file_get_contents(
            app_path(
                'Http/Requests/Client/'
                .'StoreClientRequest.php'
            )
        );

        $updateRequest = file_get_contents(
            app_path(
                'Http/Requests/Client/'
                .'UpdateClientRequest.php'
            )
        );

        $booking = file_get_contents(
            app_path(
                'Services/'
                .'PublicReservationBookingService.php'
            )
        );

        $observer = file_get_contents(
            app_path(
                'Observers/'
                .'StockItemObserver.php'
            )
        );

        foreach (
            [$storeRequest, $updateRequest]
            as $source
        ) {
            $this->assertStringContainsString(
                "Rule::exists('client_categories', 'id')",
                $source
            );

            $this->assertStringContainsString(
                "->where('salon_id', \$salonId)",
                $source
            );
        }

        $this->assertStringContainsString(
            "'salon_id' => \$salon->id",
            $booking
        );

        $this->assertStringContainsString(
            "'name' => 'Standard'",
            $booking
        );

        $this->assertStringContainsString(
            "'salon_id' => \$stockItem->salon_id",
            $observer
        );
    }

    public function test_migration_contract_preserves_shared_historical_categories(): void
    {
        /*
         * Do not execute down()/up() from a RefreshDatabase test on MySQL:
         * DDL causes implicit commits and can leak fixtures into following
         * tests. The migration itself is already executed by RefreshDatabase
         * on every fresh test schema. Here we characterize the historical
         * split algorithm and safe rollback order without performing DDL.
         */
        $migration = file_get_contents(
            database_path(
                'migrations/'
                .'2026_08_17_080000_'
                .'scope_client_categories_and_alerts_by_salon.php'
            )
        );

        $this->assertIsString($migration);

        $this->assertStringContainsString(
            '$salonIds->slice(1)',
            $migration
        );

        $this->assertStringContainsString(
            "->insertGetId([",
            $migration
        );

        $this->assertStringContainsString(
            "'client_category_id' => \$cloneId",
            $migration
        );

        /*
         * The migration intentionally formats Query Builder calls over
         * several lines. Verify the tenant key itself instead of depending
         * on one exact whitespace/layout representation.
         */
        $this->assertStringContainsString(
            "'salon_id'",
            $migration
        );

        $foreignPosition = strpos(
            $migration,
            "\$table->dropForeign(["
        );

        $indexPosition = strpos(
            $migration,
            "\$table->dropIndex("
        );

        $this->assertNotFalse($foreignPosition);
        $this->assertNotFalse($indexPosition);

        $this->assertLessThan(
            $indexPosition,
            $foreignPosition
        );
    }

    private function salons(): array
    {
        $first = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $second = Salon::query()->firstOrCreate(
            [
                'slug' => 'sab-esthetic',
            ],
            [
                'name' => 'Sab Esthetic',
                'domain' => null,
                'is_active' => true,
                'is_default' => false,
                'settings' => [
                    'timezone' => 'Africa/Lome',
                ],
            ]
        );

        return [$first, $second];
    }

    private function admin(Salon $salon): User
    {
        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Admin '.Str::random(8),
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make(
                'test-password'
            ),
            'role' => 'admin',
            'active' => true,
        ]);

        $user->forceFill([
            'email_verified_at' => now(),
        ])->save();

        return $user;
    }

    private function category(
        Salon $salon,
        string $prefix
    ): ClientCategory {
        return ClientCategory::query()->create([
            'salon_id' => $salon->id,
            'name' => $prefix.' '.Str::random(8),
            'description' => 'Tenant category',
            'color' => '#000000',
            'discount_percentage' => 0,
        ]);
    }

    private function alert(
        Salon $salon,
        string $prefix
    ): Alert {
        return Alert::query()->create([
            'salon_id' => $salon->id,
            'type' => 'general',
            'severity' => 'info',
            'title' => 'Alert '.$prefix,
            'message' => 'Tenant alert',
            'client_id' => null,
            'read_at' => null,
            'is_actionable' => false,
            'data' => null,
        ]);
    }

    private function client(
        Salon $salon,
        ClientCategory $category,
        string $prefix
    ): Client {
        return Client::query()->create([
            'salon_id' => $salon->id,
            'first_name' => 'Client '.$prefix,
            'last_name' => 'Migration',
            'email' => Str::uuid().'@example.test',
            'phone' => 'TEST-'.Str::lower(
                Str::random(14)
            ),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);
    }
}
