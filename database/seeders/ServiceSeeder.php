<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Service;

class ServiceSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        Service::create([
            'name' => 'Haircut',
            'description' => 'A classic haircut for gentlemen.',
            'price' => 5000,
            'duration_minutes' => 30,
            'is_active' => true,
        ]);

        Service::create([
            'name' => 'Beard Trim',
            'description' => 'Grooming and styling of the beard.',
            'price' => 2500,
            'duration_minutes' => 15,
            'is_active' => true,
        ]);

        Service::create([
            'name' => 'Full Service Package',
            'description' => 'Haircut, beard trim, and facial massage.',
            'price' => 10000,
            'duration_minutes' => 60,
            'is_active' => true,
        ]);
        
        Service::create([
            'name' => 'Hair Coloring',
            'description' => 'Premium coloring service for hair.',
            'price' => 15000,
            'duration_minutes' => 90,
            'is_active' => true,
        ]);
    }
}
