<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\ProductCategory;
use App\Models\Salon;
use App\Models\ServiceCategory;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CatalogResourceTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_tables_have_salon_context(): void
    {
        foreach ([
            'product_categories',
            'service_categories',
            'subscription_plans',
        ] as $table) {
            $this->assertTrue(
                Schema::hasColumn(
                    $table,
                    'salon_id'
                )
            );
        }
    }

    public function test_product_categories_are_isolated_and_names_can_repeat_cross_salon(): void
    {
        [$salonA, $salonB] = $this->salons();

        /*
         * The default salon legitimately owns the eight historical product
         * categories after the 5K33A backfill. Use the second salon as the
         * current tenant so this assertion is independent from legacy seed
         * data while still proving cross-salon name reuse and isolation.
         */
        ProductCategory::query()->create([
            'salon_id' => $salonA->id,
            'name' => 'Shared product category',
            'description' => 'A',
        ]);

        $local = ProductCategory::query()->create([
            'salon_id' => $salonB->id,
            'name' => 'Shared product category',
            'description' => 'B',
        ]);

        Sanctum::actingAs(
            $this->admin($salonB)
        );

        $this->getJson('/api/product-categories')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath(
                '0.id',
                $local->id
            )
            ->assertJsonPath(
                '0.description',
                'B'
            );
    }

    public function test_foreign_product_category_is_not_accessible(): void
    {
        [$salonA, $salonB] = $this->salons();

        $foreign = ProductCategory::query()->create([
            'salon_id' => $salonB->id,
            'name' => 'Foreign product',
            'description' => null,
        ]);

        Sanctum::actingAs(
            $this->admin($salonA)
        );

        $this->getJson(
            '/api/product-categories/'.$foreign->id
        )->assertNotFound();

        $this->deleteJson(
            '/api/product-categories/'.$foreign->id
        )->assertNotFound();

        $this->assertDatabaseHas(
            'product_categories',
            [
                'id' => $foreign->id,
                'salon_id' => $salonB->id,
            ]
        );
    }

    public function test_service_categories_are_isolated(): void
    {
        [$salonA, $salonB] = $this->salons();

        $local = ServiceCategory::query()->create([
            'salon_id' => $salonA->id,
            'name' => 'Local service category',
            'subtitle' => null,
            'order_index' => 1,
            'is_active' => true,
        ]);

        ServiceCategory::query()->create([
            'salon_id' => $salonB->id,
            'name' => 'Foreign service category',
            'subtitle' => null,
            'order_index' => 1,
            'is_active' => true,
        ]);

        Sanctum::actingAs(
            $this->admin($salonA)
        );

        $this->getJson('/api/service-categories')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath(
                '0.id',
                $local->id
            );
    }

    public function test_subscription_plans_are_isolated(): void
    {
        [$salonA, $salonB] = $this->salons();

        $local = $this->plan($salonA);
        $foreign = $this->plan($salonB);

        Sanctum::actingAs(
            $this->admin($salonA)
        );

        $this->getJson('/api/subscription-plans')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath(
                '0.id',
                $local->id
            );

        $this->getJson(
            '/api/subscription-plans/'.$foreign->id
        )->assertNotFound();
    }

    public function test_subscription_rejects_foreign_plan(): void
    {
        [$salonA, $salonB] = $this->salons();

        $client = $this->client($salonA);
        $foreignPlan = $this->plan($salonB);

        Sanctum::actingAs(
            $this->admin($salonA)
        );

        $this->postJson('/api/subscriptions', [
            'client_id' => $client->id,
            'subscription_plan_id' => $foreignPlan->id,
            'start_date' => now()->toDateString(),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(
                'subscription_plan_id'
            );
    }

    public function test_salon_id_is_hidden_from_catalog_json(): void
    {
        [$salonA] = $this->salons();

        $category = ProductCategory::query()->create([
            'salon_id' => $salonA->id,
            'name' => 'Hidden tenant',
            'description' => null,
        ]);

        $this->assertArrayNotHasKey(
            'salon_id',
            $category->toArray()
        );
    }

    public function test_migration_backfills_only_the_default_salon_without_cloning(): void
    {
        $source = file_get_contents(
            database_path(
                'migrations/'
                .'2026_08_17_084500_'
                .'scope_catalog_resources_by_salon.php'
            )
        );

        $this->assertIsString($source);

        $this->assertStringContainsString(
            "'salon_id' => \$defaultSalonId",
            $source
        );

        $this->assertStringNotContainsString(
            'insertGetId',
            $source
        );

        $this->assertStringContainsString(
            'product_categories_salon_name_unique',
            $source
        );
    }

    private function salons(): array
    {
        $first = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $second = Salon::query()->create([
            'name' => 'Tenant B '.Str::random(6),
            'slug' => 'tenant-b-'
                .Str::lower(Str::random(8)),
            'domain' => null,
            'is_active' => true,
            'is_default' => false,
            'settings' => [
                'timezone' => 'Africa/Lome',
            ],
        ]);

        return [$first, $second];
    }

    private function admin(
        Salon $salon
    ): User {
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

    private function plan(
        Salon $salon
    ): SubscriptionPlan {
        return SubscriptionPlan::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Plan '.Str::random(8),
            'description' => null,
            'price' => 1000,
            'duration_days' => 30,
            'max_uses' => 3,
            'is_active' => true,
        ]);
    }

    private function client(
        Salon $salon
    ): Client {
        $category = ClientCategory::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Category '.Str::random(8),
            'description' => null,
            'color' => '#000000',
            'discount_percentage' => 0,
        ]);

        return Client::query()->create([
            'salon_id' => $salon->id,
            'first_name' => 'Client',
            'last_name' => 'Test',
            'email' => Str::uuid().'@example.test',
            'phone' => 'TEST-'
                .Str::lower(Str::random(14)),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);
    }
}
