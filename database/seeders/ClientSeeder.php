<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Client;
use App\Models\ClientCategory;

class ClientSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $categories = ClientCategory::all();

        if ($categories->isEmpty()) {
            return;
        }

        Client::create([
            'first_name' => 'Jean',
            'last_name' => 'Dupont',
            'phone' => '+22890123456',
            'email' => 'jean.dupont@email.com',
            'client_category_id' => $categories->firstWhere('name', 'Standard')->id,
        ]);

        Client::create([
            'first_name' => 'Ahmed',
            'last_name' => 'Sow',
            'phone' => '+22891234567',
            'email' => 'ahmed.sow@email.com',
            'client_category_id' => $categories->firstWhere('name', 'VIP')->id,
        ]);

        Client::create([
            'first_name' => 'Koffi',
            'last_name' => 'Adama',
            'phone' => '+22892345678',
            'email' => 'koffi.adama@email.com',
            'client_category_id' => $categories->firstWhere('name', 'Premium')->id,
        ]);

        Client::create([
            'first_name' => 'Paul',
            'last_name' => 'Meyer',
            'phone' => '+22893456789',
            'client_category_id' => $categories->firstWhere('name', 'Standard')->id,
        ]);
    }
}
