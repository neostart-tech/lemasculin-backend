<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Employee;
use App\Models\Referral;
use App\Models\Reservation;
use App\Models\Salon;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;


class TwoSalonIntegrationTest extends TestCase
{

    use RefreshDatabase;

    private Salon $leMasculin;
    private Salon $sabEsthetic;
    private ClientCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leMasculin = Salon::query()->updateOrCreate(
            ['slug' => 'le-masculin'],
            [
                'name' => 'Le Masculin',
                'domain' => null,
                'email' => null,
                'phone' => null,
                'address' => null,
                'logo' => null,
                'is_active' => true,
                'is_default' => true,
                'settings' => [
                    'currency' => 'XOF',
                    'timezone' => 'Africa/Lome',
                    'reservation_enabled' => true,
                ],
            ]
        );

        $this->sabEsthetic = Salon::query()->updateOrCreate(
            ['slug' => 'sab-esthetic'],
            [
                'name' => 'Sab Esthetic',
                'domain' => null,
                'email' => null,
                'phone' => null,
                'address' => null,
                'logo' => null,
                'is_active' => true,
                'is_default' => false,
                'settings' => [
                    'currency' => 'XOF',
                    'timezone' => 'Africa/Lome',
                    'reservation_enabled' => true,
                ],
            ]
        );

        $this->category = ClientCategory::query()->firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );
    }

    public function test_admins_only_receive_clients_from_their_salon(): void
    {
        $masculinAdmin = $this->createUser($this->leMasculin, 'admin');
        $sabAdmin = $this->createUser($this->sabEsthetic, 'admin');

        $masculinClient = $this->createClient($this->leMasculin, 'LM');
        $sabClient = $this->createClient($this->sabEsthetic, 'SAB');

        Sanctum::actingAs($masculinAdmin);

        $response = $this->getJson('/api/clients');

        $response->assertOk();
        $this->assertResponseContainsId($response->json(), $masculinClient->id);
        $this->assertResponseDoesNotContainId($response->json(), $sabClient->id);

        Sanctum::actingAs($sabAdmin);

        $response = $this->getJson('/api/clients');

        $response->assertOk();
        $this->assertResponseContainsId($response->json(), $sabClient->id);
        $this->assertResponseDoesNotContainId($response->json(), $masculinClient->id);
    }

    public function test_admins_only_receive_employees_and_services_from_their_salon(): void
    {
        $masculinAdmin = $this->createUser($this->leMasculin, 'admin');
        $sabAdmin = $this->createUser($this->sabEsthetic, 'admin');

        $masculinEmployee = $this->createEmployee($this->leMasculin, 'LM');
        $sabEmployee = $this->createEmployee($this->sabEsthetic, 'SAB');

        $masculinService = $this->createService($this->leMasculin, 'LM');
        $sabService = $this->createService($this->sabEsthetic, 'SAB');

        Sanctum::actingAs($masculinAdmin);

        $employees = $this->getJson('/api/employees');
        $employees->assertOk();
        $this->assertResponseContainsId($employees->json(), $masculinEmployee->id);
        $this->assertResponseDoesNotContainId($employees->json(), $sabEmployee->id);

        $services = $this->getJson('/api/services');
        $services->assertOk();
        $this->assertResponseContainsId($services->json(), $masculinService->id);
        $this->assertResponseDoesNotContainId($services->json(), $sabService->id);

        Sanctum::actingAs($sabAdmin);

        $employees = $this->getJson('/api/employees');
        $employees->assertOk();
        $this->assertResponseContainsId($employees->json(), $sabEmployee->id);
        $this->assertResponseDoesNotContainId($employees->json(), $masculinEmployee->id);

        $services = $this->getJson('/api/services');
        $services->assertOk();
        $this->assertResponseContainsId($services->json(), $sabService->id);
        $this->assertResponseDoesNotContainId($services->json(), $masculinService->id);
    }

    public function test_public_reservation_is_created_for_sab_esthetic(): void
    {
        $service = $this->createService($this->sabEsthetic, 'PUBLIC');
        $employee = $this->createEmployee($this->sabEsthetic, 'PUBLIC');
        $scheduledDate = now()->addDays(7);
        $phone = 'TEST-SAB-'.Str::lower(Str::random(10));

        $employee->services()->attach($service->id);
        $employee->workingHours()->create([
            'day_of_week' => $scheduledDate->dayOfWeekIso,
            'start_time' => '09:00:00',
            'end_time' => '19:00:00',
            'is_active' => true,
        ]);

        $response = $this
            ->withHeader('X-Salon-Slug', 'sab-esthetic')
            ->postJson('/api/public/reservations', [
                'service_id' => $service->id,
                'date' => $scheduledDate->toDateString(),
                'time' => '10:00',
                'nom' => 'Cliente Sab Test',
                'tel' => $phone,
                'expert' => (string) $employee->id,
            ]);

        $response
            ->assertCreated()
            ->assertJsonPath(
                'message',
                'Réservation confirmée avec succès.'
            );

        $reservationId = $response->json('reservation.id');

        $reservation = Reservation::query()->findOrFail($reservationId);

        $this->assertSame($this->sabEsthetic->id, $reservation->salon_id);
        $this->assertSame($service->id, $reservation->service_id);
        $this->assertSame($employee->id, $reservation->employee_id);

        $client = Client::query()->findOrFail($reservation->client_id);
        $this->assertSame($this->sabEsthetic->id, $client->salon_id);

        $response->assertJsonMissingPath('reservation.salon_id');
    }

    public function test_default_public_context_still_targets_le_masculin(): void
    {
        $service = $this->createService($this->leMasculin, 'DEFAULT');
        $employee = $this->createEmployee($this->leMasculin, 'DEFAULT');

        $employee->services()->attach($service->id);

        foreach (range(1, 7) as $dayOfWeek) {
            $employee->workingHours()->create([
                'day_of_week' => $dayOfWeek,
                'start_time' => '09:00:00',
                'end_time' => '19:00:00',
                'is_active' => true,
            ]);
        }


        $response = $this->postJson('/api/public/reservations', [
            'service_id' => $service->id,
            'date' => now()->addDays(8)->toDateString(),
            'time' => '11:00',
            'nom' => 'Client Masculin Test',
            'tel' => 'TEST-LM-'.Str::lower(Str::random(10)),
            'expert' => (string) $employee->id,
        ]);

        $response->assertCreated();

        $reservation = Reservation::query()
            ->findOrFail($response->json('reservation.id'));

        $this->assertSame($this->leMasculin->id, $reservation->salon_id);
    }

    public function test_cross_salon_referral_rewards_origin_client_once(): void
    {
        $originAdmin = $this->createUser($this->leMasculin, 'admin');
        $conversionAdmin = $this->createUser($this->sabEsthetic, 'admin');

        $referrer = $this->createClient($this->leMasculin, 'REFERRER');
        $referree = $this->createClient($this->sabEsthetic, 'REFERREE');
        $initialPoints = $referrer->loyalty_points;
        $awardedPoints = 25;

        Sanctum::actingAs($originAdmin);

        $createResponse = $this->postJson('/api/referrals', [
            'referrer_id' => $referrer->id,
            'code' => 'TEST-'.Str::upper(Str::random(12)),
            'points_awarded' => $awardedPoints,
        ]);

        $createResponse->assertCreated();
        $referralId = $createResponse->json('id');

        $referral = Referral::query()->findOrFail($referralId);
        $this->assertSame(
            $this->leMasculin->id,
            $referral->origin_salon_id
        );

        $referral->update(['referree_id' => $referree->id]);

        Sanctum::actingAs($conversionAdmin);

        $firstConversion = $this->postJson(
            "/api/referrals/{$referral->id}/convert"
        );

        $firstConversion->assertOk();

        $referral->refresh();
        $referrer->refresh();

        $this->assertSame('completed', $referral->status);
        $this->assertSame(
            $this->sabEsthetic->id,
            $referral->conversion_salon_id
        );
        $this->assertSame(
            $initialPoints + $awardedPoints,
            $referrer->loyalty_points
        );

        $secondConversion = $this->postJson(
            "/api/referrals/{$referral->id}/convert"
        );

        $this->assertContains(
            $secondConversion->status(),
            [200, 409, 422]
        );

        $referrer->refresh();

        $this->assertSame(
            $initialPoints + $awardedPoints,
            $referrer->loyalty_points
        );
    }

    public function test_salon_header_cannot_override_authenticated_admin_salon(): void
    {
        $masculinAdmin = $this->createUser($this->leMasculin, 'admin');

        $masculinClient = $this->createClient($this->leMasculin, 'HEADER-LM');
        $sabClient = $this->createClient($this->sabEsthetic, 'HEADER-SAB');

        Sanctum::actingAs($masculinAdmin);

        $response = $this
            ->withHeader('X-Salon-Slug', 'sab-esthetic')
            ->getJson('/api/clients');

        $response->assertOk();
        $this->assertResponseContainsId($response->json(), $masculinClient->id);
        $this->assertResponseDoesNotContainId($response->json(), $sabClient->id);
    }

    private function createUser(Salon $salon, string $role): User
    {
        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Test '.$salon->slug.' '.Str::random(8),
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make('test-password'),
            'role' => $role,
        ]);
    }

    private function createClient(Salon $salon, string $prefix): Client
    {
        return Client::query()->create([
            'salon_id' => $salon->id,
            'first_name' => $prefix,
            'last_name' => 'Integration',
            'email' => Str::uuid().'@example.test',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'client_category_id' => $this->category->id,
            'loyalty_points' => 0,
        ]);
    }

    private function createEmployee(Salon $salon, string $prefix): Employee
    {
        return Employee::query()->create([
            'salon_id' => $salon->id,
            'first_name' => $prefix,
            'last_name' => 'Integration',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'position' => 'staff',
            'is_active' => true,
        ]);
    }

    private function createService(Salon $salon, string $prefix): Service
    {
        $attributes = [
            'salon_id' => $salon->id,
            'name' => $prefix.' '.Str::random(8),
            'description' => 'Service de test d’intégration',
            'price' => 5000,
            'duration_minutes' => 45,
            'is_active' => true,
        ];

        $service = new Service();
        $service->forceFill($attributes);
        $service->save();

        return $service;
    }

    private function assertResponseContainsId(array $payload, int $id): void
    {
        $ids = $this->extractIds($payload);

        $this->assertContains(
            $id,
            $ids,
            "L'identifiant {$id} est absent de la réponse."
        );
    }

    private function assertResponseDoesNotContainId(
        array $payload,
        int $id
    ): void {
        $ids = $this->extractIds($payload);

        $this->assertNotContains(
            $id,
            $ids,
            "L'identifiant {$id} ne devrait pas être visible."
        );
    }

    private function extractIds(array $payload): array
    {
        $items = $payload['data'] ?? $payload;

        if (!is_array($items)) {
            return [];
        }

        return collect($items)
            ->filter(fn ($item) => is_array($item) && array_key_exists('id', $item))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }
}
