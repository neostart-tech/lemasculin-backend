<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Salon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClientCrudIdentityNormalizationTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;

    private User $admin;

    private ClientCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $this->admin = $this->createAdmin(
            $this->salon,
            'admin-crud@example.test'
        );

        $this->category = ClientCategory::query()->firstOrCreate(
            [
                'salon_id' => $this->salon->id,
                'name' => 'Standard',
            ],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );

        Sanctum::actingAs($this->admin);
    }

    public function test_store_normalizes_email_and_international_phone(): void
    {
        $response = $this->postJson(
            '/api/clients',
            $this->payload([
                'email' => ' Client@Example.Test ',
                'phone' => '+228 90 11 22 41',
            ])
        );

        $response
            ->assertCreated()
            ->assertJsonPath(
                'email',
                'client@example.test'
            )
            ->assertJsonPath(
                'phone',
                '+22890112241'
            )
            ->assertJsonMissingPath(
                'email_normalized'
            )
            ->assertJsonMissingPath(
                'phone_normalized'
            );

        $this->assertDatabaseHas(
            'clients',
            [
                'salon_id' => $this->salon->id,
                'email' => 'client@example.test',
                'email_normalized' => 'client@example.test',
                'phone' => '+22890112241',
                'phone_normalized' => '+22890112241',
            ]
        );
    }

    public function test_store_normalizes_national_phone_with_explicit_country(): void
    {
        $this->postJson(
            '/api/clients',
            $this->payload([
                'phone' => '90 11 22 42',
                'phone_country' => 'TG',
            ])
        )
            ->assertCreated()
            ->assertJsonPath(
                'phone',
                '+22890112242'
            );

        $this->assertDatabaseHas(
            'clients',
            [
                'salon_id' => $this->salon->id,
                'phone' => '+22890112242',
                'phone_normalized' => '+22890112242',
            ]
        );
    }

    public function test_equivalent_phone_is_rejected_inside_same_salon(): void
    {
        $this->postJson(
            '/api/clients',
            $this->payload([
                'phone' => '+228 90 11 22 43',
            ])
        )->assertCreated();

        $this->postJson(
            '/api/clients',
            $this->payload([
                'email' => 'second@example.test',
                'phone' => '00228 90 11 22 43',
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(
                'phone'
            );

        $this->assertSame(
            1,
            Client::query()
                ->where('salon_id', $this->salon->id)
                ->where(
                    'phone_normalized',
                    '+22890112243'
                )
                ->count()
        );
    }

    public function test_equivalent_email_is_rejected_inside_same_salon(): void
    {
        $this->postJson(
            '/api/clients',
            $this->payload([
                'email' => 'client@example.test',
                'phone' => '+22890112244',
            ])
        )->assertCreated();

        $this->postJson(
            '/api/clients',
            $this->payload([
                'email' => ' CLIENT@EXAMPLE.TEST ',
                'phone' => '+22890112245',
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(
                'email'
            );
    }

    public function test_same_canonical_phone_is_allowed_in_another_salon(): void
    {
        $this->postJson(
            '/api/clients',
            $this->payload([
                'phone' => '+22890112246',
            ])
        )->assertCreated();

        $otherSalon = Salon::query()->create([
            'name' => 'Other CRUD Salon',
            'slug' => 'other-crud-salon',
            'is_active' => true,
            'is_default' => false,
            'settings' => [
                'timezone' => 'Africa/Lome',
            ],
        ]);

        $otherAdmin = $this->createAdmin(
            $otherSalon,
            'other-admin@example.test'
        );

        $otherCategory = ClientCategory::query()->create([
            'salon_id' => $otherSalon->id,
            'name' => 'Standard',
            'description' => 'Clients réguliers',
            'discount_percentage' => 0,
            'color' => '#9a6642',
        ]);

        Sanctum::actingAs($otherAdmin);

        $this->postJson(
            '/api/clients',
            $this->payload([
                'email' => 'other-client@example.test',
                'phone' => '00228 90 11 22 46',
                'client_category_id' => $otherCategory->id,
            ])
        )->assertCreated();

        $this->assertSame(
            2,
            Client::query()
                ->where(
                    'phone_normalized',
                    '+22890112246'
                )
                ->count()
        );
    }

    public function test_update_normalizes_changed_email_and_phone(): void
    {
        $client = $this->createClient(
            phone: '+22890112247',
            email: 'before@example.test'
        );

        $this->putJson(
            '/api/clients/'.$client->id,
            [
                'email' => ' AFTER@EXAMPLE.TEST ',
                'phone' => '90 11 22 48',
                'phone_country' => 'TG',
            ]
        )
            ->assertOk()
            ->assertJsonPath(
                'email',
                'after@example.test'
            )
            ->assertJsonPath(
                'phone',
                '+22890112248'
            )
            ->assertJsonMissingPath(
                'email_normalized'
            )
            ->assertJsonMissingPath(
                'phone_normalized'
            );

        $this->assertDatabaseHas(
            'clients',
            [
                'id' => $client->id,
                'email' => 'after@example.test',
                'email_normalized' => 'after@example.test',
                'phone' => '+22890112248',
                'phone_normalized' => '+22890112248',
            ]
        );
    }

    public function test_client_contact_update_never_changes_linked_user_identity(): void
    {
        $clientUser = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Linked Client User',
            'email' => 'identity@example.test',
            'phone' => '+22890112249',
            'password' => Hash::make('test-password'),
            'role' => 'client',
            'active' => true,
        ]);

        $clientUser->forceFill([
            'email_verified_at' => now(),
            'phone_verified_at' => now(),
        ])->save();

        $client = $this->createClient(
            phone: '+22890112249',
            email: 'identity@example.test',
            user: $clientUser
        );

        $this->putJson(
            '/api/clients/'.$client->id,
            [
                'email' => 'profile-only@example.test',
                'phone' => '+22890112250',
            ]
        )->assertOk();

        $clientUser->refresh();

        $this->assertSame(
            'identity@example.test',
            $clientUser->email_normalized
        );

        $this->assertSame(
            '+22890112249',
            $clientUser->phone_normalized
        );

        $this->assertNotNull(
            $clientUser->email_verified_at
        );

        $this->assertNotNull(
            $clientUser->phone_verified_at
        );
    }

    public function test_national_phone_without_country_remains_legacy(): void
    {
        $this->postJson(
            '/api/clients',
            $this->payload([
                'phone' => '90 11 22 51',
            ])
        )->assertCreated();

        $this->assertDatabaseHas(
            'clients',
            [
                'salon_id' => $this->salon->id,
                'phone' => '90 11 22 51',
                'phone_normalized' => null,
            ]
        );
    }

    public function test_unknown_phone_country_is_rejected(): void
    {
        $this->postJson(
            '/api/clients',
            $this->payload([
                'phone' => '90 11 22 52',
                'phone_country' => 'ZZ',
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(
                'phone_country'
            );
    }

    private function payload(
        array $overrides = []
    ): array {
        return array_merge(
            [
                'first_name' => 'Cliente',
                'last_name' => 'CRUD',
                'email' => 'client-'.uniqid().'@example.test',
                'phone' => '+22890112240',
                'client_category_id' => $this->category->id,
            ],
            $overrides
        );
    }

    private function createAdmin(
        Salon $salon,
        string $email
    ): User {
        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Admin CRUD',
            'email' => $email,
            'password' => Hash::make('test-password'),
            'role' => 'admin',
            'active' => true,
        ]);

        $user->forceFill([
            'email_verified_at' => now(),
        ])->save();

        return $user;
    }

    private function createClient(
        string $phone,
        ?string $email = null,
        ?User $user = null
    ): Client {
        return Client::query()->create([
            'salon_id' => $this->salon->id,
            'user_id' => $user?->id,
            'first_name' => 'Existing',
            'last_name' => 'CRUD',
            'email' => $email,
            'email_normalized' => $email,
            'phone' => $phone,
            'phone_normalized' => $phone,
            'client_category_id' => $this->category->id,
            'loyalty_points' => 0,
        ]);
    }
}
