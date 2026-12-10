<?php

namespace Database\Seeders;

use App\Models\DeliveryZone;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/** Données d'exemple (SEED_DEMO_DATA=true) : soins du site, un employé, quelques produits et zones de livraison. */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $services = [
            ['coupe-signature', 'Coupe Signature', 'coiffure', 45, 'Une coupe personnalisée adaptée à votre morphologie et à votre style par nos maîtres coiffeurs.', true, '50% 50%'],
            ['taille-de-barbe', 'Taille de Barbe', 'barbe', 30, 'Sculpture précise aux ciseaux et tondeuse, finitions au rasoir et application d’huiles essentielles.', true, '50% 50%'],
            ['rasage-classique', 'Rasage Classique', 'barbe', 30, 'Le rituel traditionnel au coupe-chou avec serviettes chaudes pour une peau incroyablement lisse.', false, '50% 50%'],
            ['soin-du-visage', 'Soin du Visage', 'visage', 45, 'Nettoyage profond, gommage et hydratation intense pour une peau masculine rafraîchie.', false, '50% 60%'],
            ['experience-royale', 'L’Expérience Royale', 'forfait', 90, 'Le forfait ultime incluant coupe premium, taille de barbe complète et massage crânien.', true, '50% 50%'],
            ['coloration-barbe', 'Coloration Barbe', 'barbe', 45, 'Uniformisez votre barbe et camouflez les poils blancs avec un résultat naturel et discret.', false, '50% 55%'],
        ];
        $ids = [];
        foreach ($services as $i => [$slug, $name, $cat, $min, $desc, $featured, $pos]) {
            $ids[] = Service::updateOrCreate(['slug' => $slug], [
                'name' => $name, 'category' => $cat, 'duration_minutes' => $min, 'description' => $desc, 'featured' => $featured,
                'image_position' => $pos, 'position' => $i + 1, 'is_active' => true,
            ])->id;
        }

        $email = 'employe.demo@lemasculin.tg';
        if (! User::where('email', $email)->exists()) {
            $password = Str::password(14, symbols: false);
            $employee = User::create(['name' => 'Employé démo', 'email' => $email, 'phone' => '90000001', 'password' => $password, 'role' => 'employee', 'active' => true, 'job_title' => 'Coiffeur']);
            $employee->services()->sync($ids);
            $this->command?->warn("Employé démo : {$email} / {$password}  (affiché une seule fois)");
        }

        foreach ([['SAB-DEMO-1', 'Huile à barbe', 'Soin', 12, 4500], ['SAB-DEMO-2', 'Cire coiffante', 'Coiffage', 20, 3500], ['SAB-DEMO-3', 'Peigne en bois', 'Accessoires', 15, 2000]] as [$sku, $name, $cat, $stock, $price]) {
            Product::firstOrCreate(['sku' => $sku], ['name' => $name, 'category' => $cat, 'current_stock' => $stock, 'unit_price' => $price, 'is_active' => true]);
        }

        foreach ([['Centre-ville', 1000, 'Dans la journée'], ['Périphérie', 2000, '24 à 48 h']] as $i => [$name, $fee, $delay]) {
            DeliveryZone::firstOrCreate(['name' => $name], ['fee' => $fee, 'delay' => $delay, 'position' => $i]);
        }
    }
}
