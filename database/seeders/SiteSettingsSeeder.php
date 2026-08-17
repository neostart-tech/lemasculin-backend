<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\SiteSetting;
use App\Models\Salon;

class SiteSettingsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $salonId = Salon::query()
            ->where(
                'slug',
                config(
                    'salons.default_slug',
                    'le-masculin'
                )
            )
            ->value('id')
            ?? Salon::query()
                ->where('is_default', true)
                ->orderBy('id')
                ->value('id');

        if (!$salonId) {
            throw new \RuntimeException(
                'Default salon is required before '
                .'seeding site settings.'
            );
        }

        SiteSetting::create([
            'salon_id' => $salonId,
            'key' => 'site_name',
            'value' => 'Le Masculin Barbershop',
            'type' => 'string',
            'group' => 'general',
            'description' => 'Display name of the website.',
        ]);

        SiteSetting::create([
            'salon_id' => $salonId,
            'key' => 'currency',
            'value' => 'XOF',
            'type' => 'string',
            'group' => 'general',
            'description' => 'Currency for the system.',
        ]);

        SiteSetting::create([
            'salon_id' => $salonId,
            'key' => 'opening_time',
            'value' => '08:00',
            'type' => 'string',
            'group' => 'business',
            'description' => 'Opening time of the shop.',
        ]);

        SiteSetting::create([
            'salon_id' => $salonId,
            'key' => 'closing_time',
            'value' => '20:00',
            'type' => 'string',
            'group' => 'business',
            'description' => 'Closing time of the shop.',
        ]);
        
        SiteSetting::create([
            'salon_id' => $salonId,
            'key' => 'contact_phone',
            'value' => '+228 90 00 00 00',
            'type' => 'string',
            'group' => 'contact',
            'description' => 'Contact phone number of the shop.',
        ]);
    }
}
