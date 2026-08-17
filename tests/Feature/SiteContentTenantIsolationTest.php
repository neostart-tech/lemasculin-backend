<?php

namespace Tests\Feature;

use App\Http\Middleware\ResolveSalon;
use App\Models\Post;
use App\Models\Salon;
use App\Models\SitePage;
use App\Models\SiteSetting;
use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SiteContentTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_site_content_tables_have_salon_context(): void
    {
        foreach ([
            'posts',
            'testimonials',
            'site_pages',
            'site_settings',
        ] as $table) {
            $this->assertTrue(
                Schema::hasColumn(
                    $table,
                    'salon_id'
                )
            );
        }
    }

    public function test_posts_are_isolated_and_slug_can_repeat_cross_salon(): void
    {
        [$salonA, $salonB] = $this->salons();

        Post::query()->create([
            'salon_id' => $salonA->id,
            'title' => 'Local A',
            'slug' => 'shared-post',
            'excerpt' => null,
            'content' => 'A',
            'is_published' => true,
            'published_at' => now(),
        ]);

        $local = Post::query()->create([
            'salon_id' => $salonB->id,
            'title' => 'Local B',
            'slug' => 'shared-post',
            'excerpt' => null,
            'content' => 'B',
            'is_published' => true,
            'published_at' => now(),
        ]);

        Sanctum::actingAs(
            $this->admin($salonB)
        );

        $this->getJson('/api/posts')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath(
                '0.id',
                $local->id
            )
            ->assertJsonPath(
                '0.content',
                'B'
            );
    }

    public function test_foreign_post_cannot_be_read_or_deleted(): void
    {
        [$salonA, $salonB] = $this->salons();

        $foreign = Post::query()->create([
            'salon_id' => $salonB->id,
            'title' => 'Foreign',
            'slug' => 'foreign-post',
            'excerpt' => null,
            'content' => 'foreign',
            'is_published' => true,
            'published_at' => now(),
        ]);

        Sanctum::actingAs(
            $this->admin($salonA)
        );

        $this->getJson(
            '/api/posts/'.$foreign->id
        )->assertNotFound();

        $this->deleteJson(
            '/api/posts/'.$foreign->id
        )->assertNotFound();

        $this->assertDatabaseHas(
            'posts',
            [
                'id' => $foreign->id,
                'salon_id' => $salonB->id,
            ]
        );
    }

    public function test_testimonials_are_isolated(): void
    {
        [$salonA, $salonB] = $this->salons();

        Testimonial::query()->create([
            'salon_id' => $salonA->id,
            'client_name' => 'A',
            'client_job' => null,
            'content' => 'A',
            'rating' => 5,
            'is_active' => true,
        ]);

        $local = Testimonial::query()->create([
            'salon_id' => $salonB->id,
            'client_name' => 'B',
            'client_job' => null,
            'content' => 'B',
            'rating' => 4,
            'is_active' => true,
        ]);

        Sanctum::actingAs(
            $this->admin($salonB)
        );

        $this->getJson('/api/testimonials')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath(
                '0.id',
                $local->id
            );
    }

    public function test_site_pages_are_isolated_on_api(): void
    {
        [$salonA, $salonB] = $this->salons();

        SitePage::query()->create([
            'salon_id' => $salonA->id,
            'slug' => 'shared-page',
            'title' => 'Page A',
            'content' => 'A',
            'is_active' => true,
        ]);

        $local = SitePage::query()->create([
            'salon_id' => $salonB->id,
            'slug' => 'shared-page',
            'title' => 'Page B',
            'content' => 'B',
            'is_active' => true,
        ]);

        Sanctum::actingAs(
            $this->admin($salonB)
        );

        $this->getJson('/api/site-pages')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath(
                '0.id',
                $local->id
            );
    }

    public function test_web_page_route_resolves_same_slug_by_salon(): void
    {
        [$salonA, $salonB] = $this->salons();

        SitePage::query()->create([
            'salon_id' => $salonA->id,
            'slug' => 'public-shared',
            'title' => 'Default',
            'content' => 'DEFAULT CONTENT',
            'is_active' => true,
        ]);

        SitePage::query()->create([
            'salon_id' => $salonB->id,
            'slug' => 'public-shared',
            'title' => 'Tenant B',
            'content' => 'TENANT B CONTENT',
            'is_active' => true,
        ]);

        /*
         * Verify the no-header fallback first. Laravel's test client keeps
         * headers added with withHeader() for subsequent requests on the
         * same test instance.
         */
        $this->getJson('/p/public-shared')
            ->assertOk()
            ->assertJsonPath(
                'content',
                'DEFAULT CONTENT'
            );

        $this->withHeader(
            'X-Salon-Slug',
            $salonB->slug
        )
            ->getJson('/p/public-shared')
            ->assertOk()
            ->assertJsonPath(
                'content',
                'TENANT B CONTENT'
            );
    }

    public function test_page_web_route_has_resolve_salon_middleware(): void
    {
        $route = app('router')
            ->getRoutes()
            ->getByName('page.show');

        $this->assertNotNull($route);

        $this->assertContains(
            ResolveSalon::class,
            $route->gatherMiddleware()
        );
    }

    public function test_site_settings_are_isolated_and_key_can_repeat_cross_salon(): void
    {
        [$salonA, $salonB] = $this->salons();

        SiteSetting::query()->create([
            'salon_id' => $salonA->id,
            'key' => 'site_name',
            'value' => 'Salon A',
            'type' => 'string',
            'group' => 'general',
        ]);

        SiteSetting::query()->create([
            'salon_id' => $salonB->id,
            'key' => 'site_name',
            'value' => 'Salon B',
            'type' => 'string',
            'group' => 'general',
        ]);

        Sanctum::actingAs(
            $this->admin($salonB)
        );

        $this->getJson(
            '/api/site/settings/general'
        )
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath(
                '0.value',
                'Salon B'
            );

        $this->postJson(
            '/api/site/settings',
            [
                'key' => 'site_name',
                'value' => 'Salon B updated',
                'type' => 'string',
                'group' => 'general',
            ]
        )->assertOk();

        $this->assertDatabaseHas(
            'site_settings',
            [
                'salon_id' => $salonA->id,
                'key' => 'site_name',
                'value' => 'Salon A',
            ]
        );

        $this->assertDatabaseHas(
            'site_settings',
            [
                'salon_id' => $salonB->id,
                'key' => 'site_name',
                'value' => 'Salon B updated',
            ]
        );
    }

    public function test_salon_id_is_hidden_from_site_content_json(): void
    {
        [$salonA] = $this->salons();

        $post = Post::query()->create([
            'salon_id' => $salonA->id,
            'title' => 'Hidden',
            'slug' => 'hidden',
            'excerpt' => null,
            'content' => 'hidden',
            'is_published' => true,
            'published_at' => now(),
        ]);

        $this->assertArrayNotHasKey(
            'salon_id',
            $post->toArray()
        );
    }

    public function test_migration_backfills_only_default_salon_without_cloning(): void
    {
        $source = file_get_contents(
            database_path(
                'migrations/'
                .'2026_08_17_085000_'
                .'scope_site_content_by_salon.php'
            )
        );

        $this->assertIsString($source);

        $this->assertStringContainsString(
            "'salon_id' => \$defaultSalonId",
            $source
        );

        $this->assertStringNotContainsString(
            'insertGetId',
            $source
        );

        $this->assertStringContainsString(
            'posts_salon_slug_unique',
            $source
        );

        $this->assertStringContainsString(
            'site_pages_salon_slug_unique',
            $source
        );

        $this->assertStringContainsString(
            'site_settings_salon_key_unique',
            $source
        );
    }

    public function test_site_settings_seeder_assigns_default_salon(): void
    {
        $source = file_get_contents(
            database_path(
                'seeders/SiteSettingsSeeder.php'
            )
        );

        $this->assertIsString($source);

        $this->assertStringContainsString(
            "'salon_id' => \$salonId",
            $source
        );

        $this->assertStringContainsString(
            "'le-masculin'",
            $source
        );
    }

    private function salons(): array
    {
        $first = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $second = Salon::query()->create([
            'name' => 'Tenant B '.Str::random(6),
            'slug' => 'tenant-b-'
                .Str::lower(Str::random(8)),
            'domain' => null,
            'is_active' => true,
            'is_default' => false,
            'settings' => [
                'timezone' => 'Africa/Lome',
            ],
        ]);

        return [$first, $second];
    }

    private function admin(
        Salon $salon
    ): User {
        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Admin '.Str::random(8),
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make(
                'test-password'
            ),
            'role' => 'admin',
            'active' => true,
        ]);

        $user->forceFill([
            'email_verified_at' => now(),
        ])->save();

        return $user;
    }
}
