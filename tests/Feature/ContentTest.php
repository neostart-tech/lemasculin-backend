<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\GalleryPhoto;
use App\Models\Message;
use App\Models\Review;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ContentTest extends TestCase
{
    use RefreshDatabase;

    private function img(string $name = 'a.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 1200, 800);
    }

    public function test_gallery_upload_reorder_and_public(): void
    {
        Storage::fake('public');
        $this->as('employee');
        $ids = [];
        foreach (['Coupe nette', 'Barbe taillée', 'Rasage chaud'] as $alt) {
            $m = $this->postJson('/api/admin/media', ['image' => $this->img()])->assertCreated()->assertJsonStructure(['id', 'url', 'width', 'height', 'variants']);
            $r = $this->postJson('/api/admin/gallery', ['media_id' => $m->json('id'), 'alt' => $alt, 'styles' => ['coupe'], 'is_visible' => true])->assertCreated();
            $ids[] = $r->json('id');
        }
        $this->assertSame([1, 2, 3], collect($ids)->map(fn ($i) => GalleryPhoto::find($i)->position)->all());

        $this->patchJson("/api/admin/gallery/{$ids[2]}", ['position' => 1])->assertOk()->assertJsonPath('position', 1);
        $this->assertSame([$ids[2], $ids[0], $ids[1]], GalleryPhoto::orderBy('position')->pluck('id')->all());

        $this->patchJson("/api/admin/gallery/{$ids[0]}", ['is_visible' => false, 'alt' => 'Cachée'])->assertOk();
        $this->getJson('/api/admin/gallery')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/public/gallery')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $ids[2]);
    }

    public function test_gallery_validation_and_rights(): void
    {
        Storage::fake('public');
        $this->as('employee');
        $this->postJson('/api/admin/gallery', ['alt' => 'x'])->assertStatus(422)->assertJsonValidationErrors(['media_id', 'alt']);
        $m = $this->postJson('/api/admin/media', ['image' => $this->img()])->json('id');
        $this->postJson('/api/admin/gallery', ['media_id' => $m, 'alt' => 'Belle coupe', 'styles' => ['nude']])->assertStatus(422)->assertJsonValidationErrors(['styles.0']);
        $this->postJson('/api/admin/media', ['image' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertStatus(422);
        $id = $this->postJson('/api/admin/gallery', ['media_id' => $m, 'alt' => 'Belle coupe'])->json('id');
        $this->deleteJson("/api/admin/gallery/$id")->assertForbidden();
        $this->as('admin')->deleteJson("/api/admin/gallery/$id")->assertNoContent();
    }

    public function test_admin_routes_need_auth(): void
    {
        $this->getJson('/api/admin/gallery')->assertUnauthorized();
        $this->as('client')->getJson('/api/admin/articles')->assertForbidden();
    }

    public function test_articles_crud_slug_and_public_visibility(): void
    {
        Storage::fake('public');
        $this->as('admin');
        $a = $this->postJson('/api/admin/articles', ['title' => 'Préparer sa peau', 'category' => 'Soins du visage', 'excerpt' => 'Un résumé assez long', 'body' => "Bonjour <script>alert(1)</script>monde\n\nTexte", 'status' => 'published', 'published_at' => '2020-01-01'])->assertCreated();
        $this->assertSame('preparer-sa-peau', $a->json('slug'));
        $this->assertStringNotContainsString('<script>', $a->json('body'));
        $b = $this->postJson('/api/admin/articles', ['title' => 'Préparer sa peau'])->assertCreated();
        $this->assertSame('preparer-sa-peau-2', $b->json('slug'));
        $this->postJson('/api/admin/articles', ['title' => 'Autre', 'slug' => 'preparer-sa-peau'])->assertStatus(422)->assertJsonValidationErrors(['slug']);
        $this->postJson('/api/admin/articles', ['title' => 'Futur', 'slug' => 'futur', 'status' => 'published', 'published_at' => now()->addDays(5)->toDateString()])->assertCreated();

        $this->getJson('/api/public/articles')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/public/articles/preparer-sa-peau')->assertOk()->assertJsonPath('title', 'Préparer sa peau');
        $this->getJson('/api/public/articles/preparer-sa-peau-2')->assertNotFound();
        $this->getJson('/api/public/articles/futur')->assertNotFound();

        $id = $a->json('id');
        $r = $this->patch("/api/admin/articles/$id", ['image' => $this->img(), 'image_alt' => 'Une photo'], ['Accept' => 'application/json'])->assertOk();
        $this->assertNotNull($r->json('image'));
        $this->patchJson("/api/admin/articles/$id", ['remove_image' => true])->assertOk()->assertJsonPath('image', null);
        $this->getJson("/api/admin/articles/$id")->assertOk();
        $this->getJson('/api/admin/articles?per_page=100')->assertOk()->assertJsonPath('meta.total', 3);
        $this->deleteJson("/api/admin/articles/$id")->assertNoContent();
        $this->assertNull(Article::find($id));
    }

    public function test_articles_employee_cannot_delete(): void
    {
        $this->as('employee');
        $id = $this->postJson('/api/admin/articles', ['title' => 'Brouillon'])->assertCreated()->json('id');
        $this->deleteJson("/api/admin/articles/$id")->assertForbidden();
    }

    public function test_reviews_flow(): void
    {
        config(['reviews.auto_publish' => false]);
        $client = $this->makeUser('client');
        $this->actingAs($client, 'sanctum');
        $this->postJson('/api/public/reviews', ['author' => 'K', 'quote' => 'court'])->assertStatus(422)->assertJsonValidationErrors(['author', 'quote']);
        $this->postJson('/api/public/reviews', ['author' => 'Kofi', 'quote' => 'Super <b>service</b> chez vous', 'service' => 'Coupe'])->assertCreated();
        $rev = Review::first();
        $this->assertSame('draft', $rev->status);
        $this->assertSame('Super service chez vous', $rev->quote);
        $this->assertSame($client->id, $rev->user_id);
        $this->getJson('/api/public/reviews')->assertOk()->assertJsonCount(0, 'data');

        $this->as('employee');
        $this->getJson('/api/admin/reviews?status=draft')->assertOk()->assertJsonPath('meta.total', 1);
        $this->patchJson("/api/admin/reviews/{$rev->id}", ['status' => 'published'])->assertOk();
        $this->getJson('/api/public/reviews')->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.status');
        $this->deleteJson("/api/admin/reviews/{$rev->id}")->assertForbidden();
        $this->as('admin')->deleteJson("/api/admin/reviews/{$rev->id}")->assertNoContent();
    }

    public function test_messages_contact_newsletter_and_admin(): void
    {
        $this->postJson('/api/public/messages', ['kind' => 'contact', 'email' => 'a@b.tg'])->assertStatus(422)->assertJsonValidationErrors(['name', 'message']);
        $this->postJson('/api/public/messages', ['kind' => 'contact', 'name' => 'Ama', 'email' => 'ama@test.tg', 'phone' => '+228 90 00 00 01', 'message' => 'Bonjour <i>vous</i>'])->assertCreated();
        $this->assertSame('90000001', Message::first()->phone);
        $this->assertSame('Bonjour vous', Message::first()->message);
        $this->postJson('/api/public/messages', ['kind' => 'newsletter', 'email' => 'N@Test.tg'])->assertCreated();
        $this->postJson('/api/public/messages', ['kind' => 'newsletter', 'email' => 'n@test.tg'])->assertOk();
        $this->assertSame(1, Message::where('kind', 'newsletter')->count());

        $this->as('employee')->getJson('/api/admin/messages')->assertForbidden();
        $this->as('admin');
        $this->getJson('/api/admin/messages?kind=newsletter')->assertOk()->assertJsonPath('meta.total', 1);
        $id = Message::where('kind', 'contact')->value('id');
        $this->patchJson("/api/admin/messages/$id", ['status' => 'bogus'])->assertStatus(422);
        $this->patchJson("/api/admin/messages/$id", ['status' => 'read'])->assertOk()->assertJsonPath('status', 'read');
        $this->deleteJson("/api/admin/messages/$id")->assertNoContent();
    }

    public function test_messages_are_throttled(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/public/messages', ['kind' => 'newsletter', 'email' => "x$i@test.tg"])->assertSuccessful();
        }
        $this->postJson('/api/public/messages', ['kind' => 'newsletter', 'email' => 'x9@test.tg'])->assertStatus(429);
    }
}
