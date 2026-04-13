<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\ClientCategory;

class ClientCategorySeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        ClientCategory::create([
            'name' => 'Standard',
            'description' => 'A basic client with regular rates.',
            'color' => '#808080',
            'discount_percentage' => 0,
        ]);

        ClientCategory::create([
            'name' => 'VIP',
            'description' => 'A loyal client with special discounts.',
            'color' => '#FFD700',
            'discount_percentage' => 10,
        ]);

        ClientCategory::create([
            'name' => 'Premium',
            'description' => 'Our best clients with exclusive benefits.',
            'color' => '#E5E4E2',
            'discount_percentage' => 20,
        ]);
    }
}
