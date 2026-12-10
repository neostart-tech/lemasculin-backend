<?php

namespace Tests\Feature;

use App\Models\DeliveryZone;
use App\Models\Product;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CatalogueTest extends TestCase
{
    use RefreshDatabase;

    public function test_stock_is_public_for_visible_products_and_full_for_staff(): void
    {
        Product::create(['name' => 'A', 'sku' => 'A1', 'unit_price' => 1000, 'current_stock' => 0, 'is_active' => true]);
        Product::create(['name' => 'B', 'sku' => 'B1', 'unit_price' => 1000, 'current_stock' => 3, 'is_active' => false]);
        $this->getJson('/api/stock')->assertOk()->assertJsonCount(1)->assertJsonPath('0.unit_price', '1000');
        $this->as('employee')->getJson('/api/stock')->assertOk()->assertJsonCount(2);
    }

    public function test_product_crud_with_image_filters_and_rights(): void
    {
        Storage::fake('public');
        $this->getJson('/api/admin/products')->assertStatus(401);
        $this->as('client')->getJson('/api/admin/products')->assertStatus(403);

        $this->as('admin');
        $this->postJson('/api/admin/products', ['name' => '', 'unit_price' => -1, 'current_stock' => 1.5])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'unit_price', 'current_stock']);

        $id = $this->post('/api/admin/products', [
            'name' => 'Huile', 'unit_price' => '4500', 'current_stock' => 5, 'is_active' => '1', 'category' => 'Soin',
            'image' => UploadedFile::fake()->image('p.jpg', 600, 600),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('unit_price', '4500')->json('id');
        $p = Product::find($id);
        $this->assertSame('SAB-'.str_pad((string) $id, 4, '0', STR_PAD_LEFT), $p->sku);
        Storage::disk('public')->assertExists($p->image);

        $this->patchJson("/api/admin/products/$id/stock", ['current_stock' => 0])->assertOk()->assertJsonPath('current_stock', 0);
        $this->getJson('/api/admin/products?availability=out')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/admin/products?search=huil&category=Soin')->assertJsonPath('meta.total', 1);
        $this->patchJson("/api/admin/products/$id", ['remove_image' => true, 'is_active' => false])->assertOk()->assertJsonPath('image', null)->assertJsonPath('is_active', false);
        $this->getJson('/api/admin/products?availability=hidden')->assertJsonPath('meta.total', 1);
        $this->deleteJson("/api/admin/products/$id")->assertNoContent();
    }

    public function test_employee_cannot_delete_product_or_service(): void
    {
        $p = Product::create(['name' => 'A', 'sku' => 'A1']);
        $s = Service::create(['name' => 'S', 'slug' => 's']);
        $this->as('employee');
        $this->deleteJson("/api/admin/products/{$p->id}")->assertStatus(403);
        $this->deleteJson("/api/admin/services/{$s->id}")->assertStatus(403);
    }

    public function test_service_crud_slug_price_and_public_list(): void
    {
        $this->as('admin');
        $this->postJson('/api/admin/services', ['name' => 'Coupe', 'description' => 'd', 'category' => 'x', 'duration_minutes' => 2])
            ->assertStatus(422)->assertJsonValidationErrors(['category', 'duration_minutes']);
        $a = $this->postJson('/api/admin/services', ['name' => 'Coupe Signature', 'description' => 'd', 'category' => 'coiffure', 'duration_minutes' => 45, 'price' => null])
            ->assertCreated()->assertJsonPath('slug', 'coupe-signature')->assertJsonPath('price', null)->json();
        $b = $this->postJson('/api/admin/services', ['name' => 'Coupe Signature', 'description' => 'd', 'category' => 'coiffure', 'duration_minutes' => 30, 'price' => '5000'])
            ->assertCreated()->assertJsonPath('slug', 'coupe-signature-2')->assertJsonPath('price', '5000')->assertJsonPath('position', 2)->json();
        $this->patchJson("/api/admin/services/{$b['id']}", ['is_active' => false])->assertOk();
        $this->patchJson("/api/admin/services/{$a['id']}", ['price' => '3000', 'featured' => true])->assertOk()->assertJsonPath('price', '3000');
        $this->patchJson("/api/admin/services/{$a['id']}", ['price' => 0])->assertStatus(422);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/public/services')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.slug', 'coupe-signature');
        $this->getJson('/api/admin/services?availability=hidden')->assertStatus(401);
    }

    public function test_opening_hours_closed_days(): void
    {
        $this->as('admin');
        $days = collect(range(1, 7))->map(fn ($d) => ['day_of_week' => $d, 'is_open' => $d < 7, 'ranges' => $d < 7 ? [['start' => '09:00', 'end' => '19:00']] : []])->all();
        $this->putJson('/api/admin/opening-hours', ['days' => $days])->assertOk()->assertJsonCount(7, 'days');
        $bad = $days;
        $bad[0]['ranges'] = [['start' => '10:00', 'end' => '09:00']];
        $this->putJson('/api/admin/opening-hours', ['days' => $bad])->assertStatus(422);
        $bad[0]['ranges'] = [];
        $this->putJson('/api/admin/opening-hours', ['days' => $bad])->assertStatus(422);

        $date = now()->addDays(10)->format('Y-m-d');
        $id = $this->postJson('/api/admin/closed-days', ['date' => $date, 'reason' => 'Congés'])->assertCreated()->json('id');
        $this->postJson('/api/admin/closed-days', ['date' => $date, 'reason' => 'x'])->assertStatus(422)->assertJsonValidationErrors('date');
        $this->postJson('/api/admin/closed-days', ['date' => '2020-01-01', 'reason' => 'x'])->assertStatus(422);
        $this->getJson('/api/admin/closed-days')->assertJsonPath('data.0.date', $date);
        $this->getJson('/api/public/opening-hours')->assertOk()->assertJsonPath('closed_days.0.reason', 'Congés')->assertJsonPath('days.6.is_open', false);
        $this->deleteJson("/api/admin/closed-days/$id")->assertNoContent();

        $this->as('employee');
        $this->getJson('/api/admin/opening-hours')->assertOk();
        $this->putJson('/api/admin/opening-hours', ['days' => $days])->assertStatus(403);
        $this->postJson('/api/admin/closed-days', ['date' => $date, 'reason' => 'x'])->assertStatus(403);
    }

    public function test_site_badges_and_zones_settings(): void
    {
        $this->getJson('/api/public/site')->assertOk()->assertJsonPath('social.tiktok', '');
        $this->as('employee');
        $this->putJson('/api/admin/site', [])->assertStatus(403);
        $this->putJson('/api/admin/client-badges', ['loyal_min_visits' => 2, 'vip_min_visits' => 5])->assertStatus(403);
        $this->putJson('/api/admin/delivery-zones', ['zones' => []])->assertStatus(403);
        $this->getJson('/api/admin/client-badges')->assertOk()->assertJsonPath('vip_min_visits', 10);

        $this->as('admin');
        $site = ['address' => 'Rue 1, Lomé', 'short_address' => 'Lomé', 'phone' => '+228 91 49 46 50', 'whatsapp_phone' => '+228 91 49 46 50', 'social' => ['instagram' => 'https://instagram.com/x', 'facebook' => '', 'tiktok' => '']];
        $this->putJson('/api/admin/site', $site)->assertOk();
        $this->putJson('/api/admin/site', [...$site, 'social' => ['instagram' => 'javascript:alert(1)']])->assertStatus(422)->assertJsonValidationErrors('social.instagram');
        $this->getJson('/api/public/site')->assertJsonPath('address', 'Rue 1, Lomé')->assertJsonPath('social.instagram', 'https://instagram.com/x');

        $this->putJson('/api/admin/client-badges', ['loyal_min_visits' => 5, 'vip_min_visits' => 5])->assertStatus(422);
        $this->putJson('/api/admin/client-badges', ['loyal_min_visits' => 3, 'vip_min_visits' => 8])->assertOk()->assertJsonPath('loyal_min_visits', 3);

        $r = $this->putJson('/api/admin/delivery-zones', ['zones' => [['id' => null, 'name' => 'Centre', 'fee' => 1000, 'delay' => 'Jour'], ['id' => null, 'name' => 'Nord', 'fee' => '0', 'delay' => '']]])->assertOk()->assertJsonCount(2, 'data');
        $centre = $r->json('data.0.id');
        $this->putJson('/api/admin/delivery-zones', ['zones' => [['id' => null, 'name' => 'A', 'fee' => 1], ['id' => null, 'name' => 'a', 'fee' => 1]]])->assertStatus(422);
        $this->putJson('/api/admin/delivery-zones', ['zones' => [['id' => $centre, 'name' => 'Centre-ville', 'fee' => 1500, 'delay' => '']]])->assertOk()->assertJsonPath('data.0.id', $centre)->assertJsonPath('data.0.fee', 1500);
        $this->assertSame(1, DeliveryZone::count());
        $this->getJson('/api/public/delivery-zones')->assertJsonPath('data.0.name', 'Centre-ville');
    }
}
