<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\SiteSetting;

class SiteSettingsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        SiteSetting::create([
            'key' => 'site_name',
            'value' => 'Le Masculin Barbershop',
            'type' => 'string',
            'group' => 'general',
            'description' => 'Display name of the website.',
        ]);

        SiteSetting::create([
            'key' => 'currency',
            'value' => 'XOF',
            'type' => 'string',
            'group' => 'general',
            'description' => 'Currency for the system.',
        ]);

        SiteSetting::create([
            'key' => 'opening_time',
            'value' => '08:00',
            'type' => 'string',
            'group' => 'business',
            'description' => 'Opening time of the shop.',
        ]);

        SiteSetting::create([
            'key' => 'closing_time',
            'value' => '20:00',
            'type' => 'string',
            'group' => 'business',
            'description' => 'Closing time of the shop.',
        ]);
        
        SiteSetting::create([
            'key' => 'contact_phone',
            'value' => '+228 90 00 00 00',
            'type' => 'string',
            'group' => 'contact',
            'description' => 'Contact phone number of the shop.',
        ]);
    }
}
