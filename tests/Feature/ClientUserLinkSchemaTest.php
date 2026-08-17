<?php

namespace Tests\Feature;

use App\Models\ClientCategory;
use App\Models\Salon;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ClientUserLinkSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_user_cannot_be_linked_to_multiple_clients(): void
    {
        $salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $category = ClientCategory::query()->firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );

        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Client Link Schema',
            'email' => 'client-link-schema@example.test',
            'phone' => '+22890112301',
            'password' => Hash::make('test-password'),
            'role' => 'client',
            'active' => true,
        ]);

        DB::table('clients')->insert([
            'salon_id' => $salon->id,
            'user_id' => $user->id,
            'first_name' => 'First',
            'last_name' => 'Linked',
            'email' => 'first-linked@example.test',
            'email_normalized' => 'first-linked@example.test',
            'phone' => '+22890112302',
            'phone_normalized' => '+22890112302',
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(
            QueryException::class
        );

        DB::table('clients')->insert([
            'salon_id' => $salon->id,
            'user_id' => $user->id,
            'first_name' => 'Second',
            'last_name' => 'Linked',
            'email' => 'second-linked@example.test',
            'email_normalized' => 'second-linked@example.test',
            'phone' => '+22890112303',
            'phone_normalized' => '+22890112303',
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_multiple_unlinked_clients_remain_allowed(): void
    {
        $salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $category = ClientCategory::query()->firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );

        foreach (
            [
                ['+22890112304', 'unlinked-one@example.test'],
                ['+22890112305', 'unlinked-two@example.test'],
            ]
            as [$phone, $email]
        ) {
            DB::table('clients')->insert([
                'salon_id' => $salon->id,
                'user_id' => null,
                'first_name' => 'Unlinked',
                'last_name' => 'Client',
                'email' => $email,
                'email_normalized' => $email,
                'phone' => $phone,
                'phone_normalized' => $phone,
                'client_category_id' => $category->id,
                'loyalty_points' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->assertSame(
            2,
            DB::table('clients')
                ->whereNull('user_id')
                ->whereIn(
                    'phone_normalized',
                    [
                        '+22890112304',
                        '+22890112305',
                    ]
                )
                ->count()
        );
    }
}
