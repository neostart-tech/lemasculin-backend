<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Employee;
use App\Models\EmployeeWorkingHour;
use App\Models\Reservation;
use App\Models\ReservationReschedule;
use App\Models\Salon;
use App\Models\Service;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReservationRescheduleTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;
    private Salon $otherSalon;
    private User $clientUser;
    private User $admin;
    private User $staff;
    private Client $client;
    private Service $service;
    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(
            CarbonImmutable::parse(
                '2026-08-04 10:00:00',
                'Africa/Lome'
            )
        );

        $this->salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $this->salon->update([
            'settings' => [
                'timezone' => 'Africa/Lome',
                'currency' => 'XOF',
            ],
        ]);

        $this->otherSalon = Salon::query()->create([
            'name' => 'Other Salon',
            'slug' => 'other-salon',
            'is_active' => true,
            'is_default' => false,
            'settings' => [
                'timezone' => 'Africa/Lome',
                'currency' => 'XOF',
            ],
        ]);

        $this->clientUser = $this->user(
            $this->salon,
            'client'
        );

        $this->admin = $this->user(
            $this->salon,
            'admin'
        );

        $this->staff = $this->user(
            $this->salon,
            'staff'
        );

        $category = ClientCategory::query()->firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );

        $this->client = Client::query()->create([
            'salon_id' => $this->salon->id,
            'user_id' => $this->clientUser->id,
            'first_name' => 'Client',
            'last_name' => 'Linked',
            'email' => Str::uuid().'@example.test',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);

        $this->service = Service::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Reschedule '.Str::random(8),
            'description' => 'Reschedule test service',
            'price' => 5000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);

        $this->employee = $this->employee(
            $this->salon,
            'Primary'
        );

        $this->configureEmployee(
            $this->employee,
            $this->service
        );
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_client_list_uses_only_explicit_user_link(): void
    {
        $unlinkedClient = Client::query()->create([
            'salon_id' => $this->salon->id,
            'user_id' => null,
            'first_name' => 'Unlinked',
            'last_name' => 'Email Match',
            'email' => $this->clientUser->email,
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'client_category_id' => $this->client
                ->client_category_id,
            'loyalty_points' => 0,
        ]);

        $linkedReservation = $this->reservation(
            $this->client,
            '2026-08-10 10:00:00'
        );

        $this->reservation(
            $unlinkedClient,
            '2026-08-11 10:00:00'
        );

        Sanctum::actingAs($this->clientUser);

        $this->getJson('/api/client/reservations')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $linkedReservation->id);
    }

    public function test_client_reschedules_once_for_free_over_24_hours(): void
    {
        $reservation = $this->reservation(
            $this->client,
            '2026-08-10 10:00:00'
        );

        Sanctum::actingAs($this->clientUser);

        $response = $this->postJson(
            "/api/client/reservations/{$reservation->id}/reschedule",
            [
                'date' => '2026-08-11',
                'time' => '10:00',
                'expert' => (string) $this->employee->id,
                'reason' => 'Changement de disponibilité',
            ]
        );

        $response
            ->assertOk()
            ->assertJsonPath(
                'message',
                'Réservation déplacée avec succès.'
            )
            ->assertJsonPath(
                'reservation.reschedule_count',
                1
            )
            ->assertJsonPath(
                'reschedule.source',
                'client'
            )
            ->assertJsonPath(
                'reschedule.was_free',
                true
            )
            ->assertJsonMissingPath(
                'reservation.salon_id'
            )
            ->assertJsonMissingPath(
                'reschedule.salon_id'
            );

        $reservation->refresh();

        $this->assertSame(
            '2026-08-11 10:00:00',
            $reservation->scheduled_at->format('Y-m-d H:i:s')
        );

        $this->assertSame(1, $reservation->reschedule_count);
        $this->assertNotNull(
            $reservation->last_rescheduled_at
        );

        $this->assertDatabaseHas(
            'reservation_reschedules',
            [
                'salon_id' => $this->salon->id,
                'reservation_id' => $reservation->id,
                'rescheduled_by_user_id' => $this->clientUser->id,
                'source' => 'client',
                'was_free' => true,
                'reason' => 'Changement de disponibilité',
            ]
        );
    }

    public function test_second_free_client_reschedule_is_rejected(): void
    {
        $reservation = $this->reservation(
            $this->client,
            '2026-08-10 10:00:00'
        );

        ReservationReschedule::query()->create([
            'salon_id' => $this->salon->id,
            'reservation_id' => $reservation->id,
            'old_employee_id' => $this->employee->id,
            'new_employee_id' => $this->employee->id,
            'rescheduled_by_user_id' => $this->clientUser->id,
            'old_scheduled_at' => '2026-08-09 10:00:00',
            'new_scheduled_at' => '2026-08-10 10:00:00',
            'source' => 'client',
            'was_free' => true,
        ]);

        Sanctum::actingAs($this->clientUser);

        $this->postJson(
            "/api/client/reservations/{$reservation->id}/reschedule",
            [
                'date' => '2026-08-11',
                'time' => '10:00',
                'expert' => 'dispo',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reservation');

        $this->assertSame(
            '2026-08-10 10:00:00',
            $reservation->fresh()
                ->scheduled_at
                ->format('Y-m-d H:i:s')
        );
    }

    public function test_client_requires_strictly_more_than_24_hours(): void
    {
        $reservation = $this->reservation(
            $this->client,
            '2026-08-05 10:00:00'
        );

        Sanctum::actingAs($this->clientUser);

        $this->postJson(
            "/api/client/reservations/{$reservation->id}/reschedule",
            [
                'date' => '2026-08-06',
                'time' => '10:00',
                'expert' => 'dispo',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reservation');

        $this->assertDatabaseCount(
            'reservation_reschedules',
            0
        );
    }

    public function test_client_cannot_reschedule_another_reservation(): void
    {
        $otherUser = $this->user(
            $this->salon,
            'client'
        );

        $otherClient = Client::query()->create([
            'salon_id' => $this->salon->id,
            'user_id' => $otherUser->id,
            'first_name' => 'Other',
            'last_name' => 'Client',
            'email' => $otherUser->email,
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'client_category_id' => $this->client
                ->client_category_id,
            'loyalty_points' => 0,
        ]);

        $reservation = $this->reservation(
            $otherClient,
            '2026-08-10 10:00:00'
        );

        Sanctum::actingAs($this->clientUser);

        $this->postJson(
            "/api/client/reservations/{$reservation->id}/reschedule",
            [
                'date' => '2026-08-11',
                'time' => '10:00',
                'expert' => 'dispo',
            ]
        )->assertNotFound();
    }

    public function test_unavailable_slot_preserves_original_reservation(): void
    {
        $reservation = $this->reservation(
            $this->client,
            '2026-08-10 10:00:00'
        );

        $this->reservation(
            $this->client,
            '2026-08-11 10:00:00'
        );

        Sanctum::actingAs($this->clientUser);

        $this->postJson(
            "/api/client/reservations/{$reservation->id}/reschedule",
            [
                'date' => '2026-08-11',
                'time' => '10:00',
                'expert' => (string) $this->employee->id,
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('time');

        $this->assertSame(
            '2026-08-10 10:00:00',
            $reservation->fresh()
                ->scheduled_at
                ->format('Y-m-d H:i:s')
        );

        $this->assertSame(
            0,
            $reservation->fresh()->reschedule_count
        );

        $this->assertDatabaseCount(
            'reservation_reschedules',
            0
        );
    }

    public function test_current_reservation_is_excluded_from_availability(): void
    {
        $reservation = $this->reservation(
            $this->client,
            '2026-08-10 10:00:00'
        );

        Sanctum::actingAs($this->clientUser);

        $this->postJson(
            "/api/client/reservations/{$reservation->id}/reschedule",
            [
                'date' => '2026-08-10',
                'time' => '10:15',
                'expert' => (string) $this->employee->id,
            ]
        )->assertOk();

        $this->assertSame(
            '2026-08-10 10:15:00',
            $reservation->fresh()
                ->scheduled_at
                ->format('Y-m-d H:i:s')
        );
    }

    public function test_admin_can_reschedule_inside_24_hours_without_using_free_change(): void
    {
        $reservation = $this->reservation(
            $this->client,
            '2026-08-05 09:00:00'
        );

        Sanctum::actingAs($this->admin);

        $response = $this->postJson(
            "/api/reservations/{$reservation->id}/reschedule",
            [
                'date' => '2026-08-05',
                'time' => '12:00',
                'expert' => (string) $this->employee->id,
                'reason' => 'Décalage administratif',
            ]
        );

        $response
            ->assertOk()
            ->assertJsonPath(
                'reschedule.source',
                'admin'
            )
            ->assertJsonPath(
                'reschedule.was_free',
                false
            );

        $this->assertDatabaseHas(
            'reservation_reschedules',
            [
                'reservation_id' => $reservation->id,
                'rescheduled_by_user_id' => $this->admin->id,
                'source' => 'admin',
                'was_free' => false,
            ]
        );
    }

    public function test_non_reschedulable_statuses_are_rejected(): void
    {
        Sanctum::actingAs($this->admin);

        foreach (
            ['completed', 'cancelled', 'no-show']
            as $status
        ) {
            $reservation = $this->reservation(
                $this->client,
                '2026-08-10 10:00:00',
                $status
            );

            $this->postJson(
                "/api/reservations/{$reservation->id}/reschedule",
                [
                    'date' => '2026-08-11',
                    'time' => '10:00',
                    'expert' => 'dispo',
                ]
            )
                ->assertUnprocessable()
                ->assertJsonValidationErrors('reservation');
        }
    }

    public function test_admin_cannot_reschedule_other_salon_reservation(): void
    {
        $otherClient = Client::query()->create([
            'salon_id' => $this->otherSalon->id,
            'user_id' => null,
            'first_name' => 'Cross',
            'last_name' => 'Salon',
            'email' => Str::uuid().'@example.test',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'client_category_id' => $this->client
                ->client_category_id,
            'loyalty_points' => 0,
        ]);

        $otherService = Service::query()->create([
            'salon_id' => $this->otherSalon->id,
            'name' => 'Other '.Str::random(8),
            'description' => 'Other salon service',
            'price' => 5000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);

        $otherEmployee = $this->employee(
            $this->otherSalon,
            'Other'
        );

        $reservation = Reservation::query()->create([
            'salon_id' => $this->otherSalon->id,
            'client_id' => $otherClient->id,
            'service_id' => $otherService->id,
            'employee_id' => $otherEmployee->id,
            'scheduled_at' => '2026-08-10 10:00:00',
            'status' => 'pending',
            'notes' => 'Cross salon test',
            'total_price' => $otherService->price,
            'deposit_required_amount' => 0,
            'deposit_paid_amount' => 0,
            'reschedule_count' => 0,
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson(
            "/api/reservations/{$reservation->id}/reschedule",
            [
                'date' => '2026-08-11',
                'time' => '10:00',
                'expert' => 'dispo',
            ]
        )->assertNotFound();

        $this->assertSame(
            '2026-08-10 10:00:00',
            $reservation->fresh()
                ->scheduled_at
                ->format('Y-m-d H:i:s')
        );
    }

    public function test_routes_enforce_client_and_admin_roles(): void
    {
        $reservation = $this->reservation(
            $this->client,
            '2026-08-10 10:00:00'
        );

        Sanctum::actingAs($this->staff);

        $this->getJson('/api/client/reservations')
            ->assertForbidden();

        $this->postJson(
            "/api/reservations/{$reservation->id}/reschedule",
            [
                'date' => '2026-08-11',
                'time' => '10:00',
            ]
        )->assertForbidden();

        $this->postJson(
            "/api/client/reservations/{$reservation->id}/reschedule",
            [
                'date' => '2026-08-11',
                'time' => '10:00',
            ]
        )->assertForbidden();
    }

    private function user(
        Salon $salon,
        string $role
    ): User {
        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => strtoupper($role).' '.Str::random(8),
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make('test-password'),
            'role' => $role,
        ]);
    }

    private function employee(
        Salon $salon,
        string $firstName
    ): Employee {
        return Employee::query()->create([
            'salon_id' => $salon->id,
            'first_name' => $firstName,
            'last_name' => 'Employee',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'position' => 'staff',
            'is_active' => true,
        ]);
    }

    private function configureEmployee(
        Employee $employee,
        Service $service
    ): void {
        $employee->services()->attach(
            $service->id,
            ['salon_id' => $this->salon->id]
        );

        foreach (range(1, 7) as $day) {
            EmployeeWorkingHour::query()->create([
                'salon_id' => $this->salon->id,
                'employee_id' => $employee->id,
                'day_of_week' => $day,
                'start_time' => '08:00:00',
                'end_time' => '20:00:00',
                'is_active' => true,
            ]);
        }
    }

    private function reservation(
        Client $client,
        string $scheduledAt,
        string $status = 'pending'
    ): Reservation {
        return Reservation::query()->create([
            'salon_id' => $client->salon_id,
            'client_id' => $client->id,
            'service_id' => $this->service->id,
            'employee_id' => $this->employee->id,
            'scheduled_at' => $scheduledAt,
            'status' => $status,
            'notes' => 'Reschedule test',
            'total_price' => $this->service->price,
            'deposit_required_amount' => 0,
            'deposit_paid_amount' => 0,
            'reschedule_count' => 0,
        ]);
    }
}
