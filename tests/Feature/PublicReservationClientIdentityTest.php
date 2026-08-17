<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Employee;
use App\Models\EmployeeWorkingHour;
use App\Models\Salon;
use App\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicReservationClientIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(
            CarbonImmutable::parse(
                '2026-08-03 08:00:00',
                'Africa/Lome'
            )
        );
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_international_phone_is_stored_with_canonical_identity(): void
    {
        [$salon, $service] = $this->createBookingContext(
            'sab-esthetic-phone-canonical'
        );

        $employee = $this->createQualifiedEmployee(
            $salon,
            $service,
            'CANONICAL'
        );

        $this->postBooking(
            $salon,
            $service,
            $employee,
            '+228 90 11 22 33'
        )->assertCreated();

        $this->assertDatabaseHas(
            'clients',
            [
                'salon_id' => $salon->id,
                'phone' => '+22890112233',
                'phone_normalized' => '+22890112233',
            ]
        );
    }

    public function test_equivalent_international_formats_reuse_same_client(): void
    {
        [$salon, $service] = $this->createBookingContext(
            'sab-esthetic-phone-reuse'
        );

        $employee = $this->createQualifiedEmployee(
            $salon,
            $service,
            'REUSE'
        );

        $this->postBooking(
            $salon,
            $service,
            $employee,
            '+228 90 11 22 33',
            time: '10:00'
        )->assertCreated();

        $this->postBooking(
            $salon,
            $service,
            $employee,
            '00228 90 11 22 33',
            time: '11:00'
        )->assertCreated();

        $this->assertSame(
            1,
            Client::query()
                ->where('salon_id', $salon->id)
                ->where(
                    'phone_normalized',
                    '+22890112233'
                )
                ->count()
        );

        $this->assertSame(
            2,
            Client::query()
                ->where('salon_id', $salon->id)
                ->where(
                    'phone_normalized',
                    '+22890112233'
                )
                ->firstOrFail()
                ->reservations()
                ->count()
        );
    }

    public function test_national_phone_with_explicit_country_is_normalized(): void
    {
        [$salon, $service] = $this->createBookingContext(
            'sab-esthetic-phone-country'
        );

        $employee = $this->createQualifiedEmployee(
            $salon,
            $service,
            'COUNTRY'
        );

        $this->postBooking(
            $salon,
            $service,
            $employee,
            '90 11 22 34',
            phoneCountry: 'TG'
        )->assertCreated();

        $this->assertDatabaseHas(
            'clients',
            [
                'salon_id' => $salon->id,
                'phone' => '+22890112234',
                'phone_normalized' => '+22890112234',
            ]
        );
    }

    public function test_national_phone_without_country_stays_legacy_and_unlinkable(): void
    {
        [$salon, $service] = $this->createBookingContext(
            'sab-esthetic-phone-legacy'
        );

        $employee = $this->createQualifiedEmployee(
            $salon,
            $service,
            'LEGACY'
        );

        $this->postBooking(
            $salon,
            $service,
            $employee,
            '90 11 22 35'
        )->assertCreated();

        $this->assertDatabaseHas(
            'clients',
            [
                'salon_id' => $salon->id,
                'phone' => '90 11 22 35',
                'phone_normalized' => null,
            ]
        );
    }

    public function test_same_canonical_phone_never_reuses_client_across_salons(): void
    {
        [$firstSalon, $firstService] =
            $this->createBookingContext(
                'phone-isolation-first'
            );

        [$secondSalon, $secondService] =
            $this->createBookingContext(
                'phone-isolation-second'
            );

        $firstEmployee = $this->createQualifiedEmployee(
            $firstSalon,
            $firstService,
            'FIRST'
        );

        $secondEmployee = $this->createQualifiedEmployee(
            $secondSalon,
            $secondService,
            'SECOND'
        );

        $this->postBooking(
            $firstSalon,
            $firstService,
            $firstEmployee,
            '+228 90 11 22 36'
        )->assertCreated();

        $this->postBooking(
            $secondSalon,
            $secondService,
            $secondEmployee,
            '00228 90 11 22 36'
        )->assertCreated();

        $clients = Client::query()
            ->where(
                'phone_normalized',
                '+22890112236'
            )
            ->orderBy('salon_id')
            ->get();

        $this->assertCount(2, $clients);

        $this->assertNotSame(
            (int) $clients[0]->salon_id,
            (int) $clients[1]->salon_id
        );
    }

    public function test_unknown_phone_country_is_rejected(): void
    {
        [$salon, $service] = $this->createBookingContext(
            'sab-esthetic-phone-country-invalid'
        );

        $employee = $this->createQualifiedEmployee(
            $salon,
            $service,
            'INVALID-COUNTRY'
        );

        $this->postBooking(
            $salon,
            $service,
            $employee,
            '90 11 22 37',
            phoneCountry: 'ZZ'
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(
                'phone_country'
            );

        $this->assertDatabaseCount(
            'reservations',
            0
        );
    }

    private function createBookingContext(
        string $slug
    ): array {
        $salon = Salon::query()->create([
            'name' => $slug,
            'slug' => $slug,
            'is_active' => true,
            'is_default' => false,
            'settings' => [
                'timezone' => 'Africa/Lome',
            ],
        ]);

        $service = Service::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Service '.$slug,
            'description' => 'Service test identité client',
            'price' => 5000,
            'duration_minutes' => 60,
            'is_active' => true,
        ]);

        return [
            $salon,
            $service,
        ];
    }

    private function createQualifiedEmployee(
        Salon $salon,
        Service $service,
        string $prefix
    ): Employee {
        $employee = Employee::query()->create([
            'salon_id' => $salon->id,
            'first_name' => $prefix,
            'last_name' => 'Téléphone',
            'phone' => 'TEST-'.strtolower($prefix),
            'position' => 'staff',
            'is_active' => true,
        ]);

        $employee->services()->attach(
            $service->id
        );

        EmployeeWorkingHour::query()->create([
            'employee_id' => $employee->id,
            'day_of_week' => 1,
            'start_time' => '09:00:00',
            'end_time' => '19:00:00',
            'is_active' => true,
        ]);

        return $employee;
    }

    private function postBooking(
        Salon $salon,
        Service $service,
        Employee $employee,
        string $phone,
        ?string $phoneCountry = null,
        string $time = '10:00'
    ) {
        $payload = [
            'service_id' => $service->id,
            'date' => '2026-08-10',
            'time' => $time,
            'nom' => 'Cliente Téléphone',
            'tel' => $phone,
            'expert' => (string) $employee->id,
        ];

        if ($phoneCountry !== null) {
            $payload['phone_country'] =
                $phoneCountry;
        }

        return $this
            ->withHeader(
                'X-Salon-Slug',
                $salon->slug
            )
            ->postJson(
                '/api/public/reservations',
                $payload
            );
    }
}
