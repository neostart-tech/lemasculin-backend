<?php

namespace Tests\Feature;

use App\Models\ClientCategory;
use App\Models\Salon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ClientIdentitySchemaTest extends TestCase
{
    use RefreshDatabase;

    private Salon $leMasculin;

    private Salon $sabEsthetic;

    private ClientCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leMasculin = Salon::query()->updateOrCreate(
            ['slug' => 'le-masculin'],
            [
                'name' => 'Le Masculin',
                'domain' => null,
                'is_default' => true,
                'is_active' => true,
            ]
        );

        $this->sabEsthetic = Salon::query()->updateOrCreate(
            ['slug' => 'sab-esthetic'],
            [
                'name' => 'Sab Esthetic',
                'domain' => null,
                'is_default' => false,
                'is_active' => true,
            ]
        );

        $this->category = ClientCategory::query()->firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );
    }

    public function test_clients_table_has_normalized_identity_columns(): void
    {
        $this->assertTrue(
            Schema::hasColumns(
                'clients',
                [
                    'email_normalized',
                    'phone_normalized',
                ]
            )
        );
    }

    public function test_same_normalized_phone_is_unique_inside_one_salon(): void
    {
        $this->insertClient(
            $this->leMasculin,
            phone: '+22822212345',
            phoneNormalized: '+22822212345'
        );

        $this->expectException(
            QueryException::class
        );

        $this->insertClient(
            $this->leMasculin,
            phone: '+228 22 21 23 45',
            phoneNormalized: '+22822212345'
        );
    }

    public function test_same_normalized_phone_is_allowed_in_another_salon(): void
    {
        $this->insertClient(
            $this->leMasculin,
            phone: '+22822212345',
            phoneNormalized: '+22822212345'
        );

        $second = $this->insertClient(
            $this->sabEsthetic,
            phone: '+22822212345',
            phoneNormalized: '+22822212345'
        );

        $this->assertNotNull($second);
    }

    public function test_same_normalized_email_is_unique_inside_one_salon(): void
    {
        $this->insertClient(
            $this->leMasculin,
            phone: '+22822212345',
            phoneNormalized: '+22822212345',
            email: ' Client@Example.Test ',
            emailNormalized: 'client@example.test'
        );

        $this->expectException(
            QueryException::class
        );

        $this->insertClient(
            $this->leMasculin,
            phone: '+22822212346',
            phoneNormalized: '+22822212346',
            email: 'client@example.test',
            emailNormalized: 'client@example.test'
        );
    }

    public function test_same_normalized_email_is_allowed_in_another_salon(): void
    {
        $this->insertClient(
            $this->leMasculin,
            phone: '+22822212345',
            phoneNormalized: '+22822212345',
            email: 'client@example.test',
            emailNormalized: 'client@example.test'
        );

        $second = $this->insertClient(
            $this->sabEsthetic,
            phone: '+22822212346',
            phoneNormalized: '+22822212346',
            email: ' Client@Example.Test ',
            emailNormalized: 'client@example.test'
        );

        $this->assertNotNull($second);
    }

    public function test_email_normalized_remains_nullable(): void
    {
        $clientId = $this->insertClient(
            $this->leMasculin,
            phone: '+22822212345',
            phoneNormalized: '+22822212345'
        );

        $this->assertDatabaseHas(
            'clients',
            [
                'id' => $clientId,
                'email' => null,
                'email_normalized' => null,
                'phone_normalized' => '+22822212345',
            ]
        );
    }

    public function test_phone_normalized_remains_nullable_during_transition(): void
    {
        $clientId = (int) DB::table('clients')->insertGetId([
            'salon_id' => $this->leMasculin->id,
            'user_id' => null,
            'first_name' => 'Legacy',
            'last_name' => 'Transition',
            'email' => null,
            'email_normalized' => null,
            'phone' => 'TEST-LEGACY-PHONE',
            'birthday' => null,
            'gender' => null,
            'loyalty_points' => 0,
            'client_category_id' => $this->category->id,
            'preferences' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertDatabaseHas(
            'clients',
            [
                'id' => $clientId,
                'phone' => 'TEST-LEGACY-PHONE',
                'phone_normalized' => null,
            ]
        );
    }

    private function insertClient(
        Salon $salon,
        string $phone,
        string $phoneNormalized,
        ?string $email = null,
        ?string $emailNormalized = null
    ): int {
        return (int) DB::table('clients')->insertGetId([
            'salon_id' => $salon->id,
            'user_id' => null,
            'first_name' => 'Identity',
            'last_name' => 'Schema',
            'email' => $email,
            'email_normalized' => $emailNormalized,
            'phone' => $phone,
            'phone_normalized' => $phoneNormalized,
            'birthday' => null,
            'gender' => null,
            'loyalty_points' => 0,
            'client_category_id' => $this->category->id,
            'preferences' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
