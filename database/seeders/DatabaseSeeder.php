<?php

namespace Database\Seeders;

use App\Models\OpeningHour;
use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Compte du gérant (identifiants lus dans .env — à changer dès la première connexion).
        User::updateOrCreate(
            ['email' => mb_strtolower((string) env('SEED_ADMIN_EMAIL', 'admin@lemasculin.tg'))],
            ['name' => 'Gérant', 'password' => (string) env('SEED_ADMIN_PASSWORD', 'ChangeMe!2026'), 'role' => 'admin', 'active' => true, 'job_title' => 'Gérant']
        );

        // Horaires par défaut : lundi–samedi 09:00–19:00, dimanche fermé (modifiable dans l'admin).
        for ($d = 1; $d <= 7; $d++) {
            OpeningHour::firstOrCreate(['day_of_week' => $d], [
                'is_open' => $d <= 6,
                'ranges' => $d <= 6 ? [['start' => '09:00', 'end' => '19:00']] : [],
            ]);
        }

        SiteSetting::firstOrCreate(['key' => 'site'], ['value' => [
            'address' => '', 'short_address' => '', 'phone' => '', 'whatsapp_phone' => '',
            'social' => ['facebook' => '', 'instagram' => '', 'tiktok' => ''],
        ]]);
        SiteSetting::firstOrCreate(['key' => 'client_badges'], ['value' => ['loyal_min_visits' => 5, 'vip_min_visits' => 10]]);

        if (filter_var(env('SEED_DEMO_DATA', false), FILTER_VALIDATE_BOOLEAN) && class_exists(DemoSeeder::class)) {
            $this->call(DemoSeeder::class);
        }
    }
}
