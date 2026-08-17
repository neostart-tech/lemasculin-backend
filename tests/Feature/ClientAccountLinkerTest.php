<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Salon;
use App\Models\User;
use App\Services\Authentication\ClientAccountLinker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ClientAccountLinkerTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;
    private ClientCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $this->category = ClientCategory::query()->firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );
    }

    public function test_verified_phone_links_matching_unlinked_client(): void
    {
        $user = $this->createUser(
            phone: '+22890112401',
            phoneVerified: true
        );

        $client = $this->createClient(
            $this->salon,
            '+22890112401'
        );

        $linked = app(ClientAccountLinker::class)
            ->linkVerifiedPhone($user);

        $this->assertNotNull($linked);
        $this->assertSame((int) $client->id, (int) $linked->id);

        $this->assertDatabaseHas('clients', [
            'id' => $client->id,
            'user_id' => $user->id,
            'salon_id' => $this->salon->id,
        ]);
    }

    public function test_unverified_phone_never_links_client(): void
    {
        $user = $this->createUser(
            phone: '+22890112402',
            phoneVerified: false
        );

        $client = $this->createClient(
            $this->salon,
            '+22890112402'
        );

        $linked = app(ClientAccountLinker::class)
            ->linkVerifiedPhone($user);

        $this->assertNull($linked);

        $this->assertDatabaseHas('clients', [
            'id' => $client->id,
            'user_id' => null,
        ]);
    }

    public function test_matching_email_alone_never_links_client(): void
    {
        $user = $this->createUser(
            email: 'shared-link@example.test',
            phone: null,
            emailVerified: true
        );

        $client = $this->createClient(
            $this->salon,
            '+22890112403',
            email: 'shared-link@example.test'
        );

        $linked = app(ClientAccountLinker::class)
            ->linkVerifiedPhone($user);

        $this->assertNull($linked);

        $this->assertDatabaseHas('clients', [
            'id' => $client->id,
            'user_id' => null,
        ]);
    }

    public function test_same_phone_in_other_salon_never_links_client(): void
    {
        $user = $this->createUser(
            phone: '+22890112404',
            phoneVerified: true
        );

        $otherSalon = Salon::query()->create([
            'name' => 'Other Link Salon',
            'slug' => 'other-link-salon',
            'is_active' => true,
            'is_default' => false,
            'settings' => ['timezone' => 'Africa/Lome'],
        ]);

        $client = $this->createClient(
            $otherSalon,
            '+22890112404'
        );

        $linked = app(ClientAccountLinker::class)
            ->linkVerifiedPhone($user);

        $this->assertNull($linked);

        $this->assertDatabaseHas('clients', [
            'id' => $client->id,
            'user_id' => null,
            'salon_id' => $otherSalon->id,
        ]);
    }

    public function test_client_already_linked_to_other_user_is_never_transferred(): void
    {
        $owner = $this->createUser(
            email: 'owner-link@example.test',
            phone: '+22890112415',
            phoneVerified: true
        );

        $requester = $this->createUser(
            email: 'requester-link@example.test',
            phone: '+22890112405',
            phoneVerified: true
        );

        /*
         * Le profil Client reste lié au propriétaire historique, mais son
         * téléphone métier correspond désormais à celui du demandeur.
         * Le rattachement ne doit jamais transférer automatiquement ce
         * Client vers un autre User.
         */
        $client = $this->createClient(
            $this->salon,
            '+22890112405',
            user: $owner
        );

        $linked = app(ClientAccountLinker::class)
            ->linkVerifiedPhone($requester);

        $this->assertNull($linked);

        $this->assertDatabaseHas('clients', [
            'id' => $client->id,
            'user_id' => $owner->id,
        ]);
    }

    public function test_user_already_linked_keeps_existing_client(): void
    {
        $user = $this->createUser(
            phone: '+22890112406',
            phoneVerified: true
        );

        $existing = $this->createClient(
            $this->salon,
            '+22890112406',
            user: $user
        );

        $linked = app(ClientAccountLinker::class)
            ->linkVerifiedPhone($user);

        $this->assertNotNull($linked);
        $this->assertSame((int) $existing->id, (int) $linked->id);

        $this->assertSame(
            1,
            Client::query()
                ->where('user_id', $user->id)
                ->count()
        );
    }

    public function test_non_client_role_never_links_client(): void
    {
        $user = $this->createUser(
            email: 'staff-link@example.test',
            phone: '+22890112407',
            phoneVerified: true,
            role: 'staff'
        );

        $client = $this->createClient(
            $this->salon,
            '+22890112407'
        );

        $linked = app(ClientAccountLinker::class)
            ->linkVerifiedPhone($user);

        $this->assertNull($linked);

        $this->assertDatabaseHas('clients', [
            'id' => $client->id,
            'user_id' => null,
        ]);
    }

    public function test_inactive_user_never_links_client(): void
    {
        $user = $this->createUser(
            email: 'inactive-link@example.test',
            phone: '+22890112408',
            phoneVerified: true,
            active: false
        );

        $client = $this->createClient(
            $this->salon,
            '+22890112408'
        );

        $linked = app(ClientAccountLinker::class)
            ->linkVerifiedPhone($user);

        $this->assertNull($linked);

        $this->assertDatabaseHas('clients', [
            'id' => $client->id,
            'user_id' => null,
        ]);
    }

    public function test_missing_canonical_phone_never_links_client(): void
    {
        $user = $this->createUser(
            phone: null,
            phoneVerified: false
        );

        $client = $this->createClient(
            $this->salon,
            '+22890112409'
        );

        $linked = app(ClientAccountLinker::class)
            ->linkVerifiedPhone($user);

        $this->assertNull($linked);

        $this->assertDatabaseHas('clients', [
            'id' => $client->id,
            'user_id' => null,
        ]);
    }

    private function createUser(
        ?string $email = null,
        ?string $phone = null,
        bool $emailVerified = false,
        bool $phoneVerified = false,
        string $role = 'client',
        bool $active = true
    ): User {
        static $counter = 0;
        $counter++;

        $email ??= 'client-link-'.$counter.'@example.test';

        $user = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Client Link '.$counter,
            'email' => $email,
            'phone' => $phone,
            'password' => Hash::make('test-password'),
            'role' => $role,
            'active' => $active,
        ]);

        $user->forceFill([
            'email_verified_at' => $emailVerified ? now() : null,
            'phone_verified_at' => $phoneVerified ? now() : null,
        ])->save();

        return $user->fresh();
    }

    private function createClient(
        Salon $salon,
        string $phone,
        ?string $email = null,
        ?User $user = null
    ): Client {
        return Client::query()->create([
            'salon_id' => $salon->id,
            'user_id' => $user?->id,
            'first_name' => 'Existing',
            'last_name' => 'Client',
            'email' => $email,
            'email_normalized' => $email,
            'phone' => $phone,
            'phone_normalized' => $phone,
            'client_category_id' => $this->category->id,
            'loyalty_points' => 0,
        ]);
    }
}
