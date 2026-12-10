<?php

namespace Tests\Feature;

use App\Models\ClosedDay;
use App\Models\OpeningHour;
use App\Models\Reservation;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BookingTest extends TestCase
{
    use RefreshDatabase;

    private Service $cut;
    private string $day;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-07 08:00:00')); // un lundi
        for ($d = 1; $d <= 7; $d++) {
            OpeningHour::create(['day_of_week' => $d, 'is_open' => $d <= 6, 'ranges' => $d <= 6 ? [['start' => '09:00', 'end' => '12:00']] : []]);
        }
        $this->cut = Service::create(['name' => 'Coupe', 'slug' => 'coupe', 'price' => 3000, 'duration_minutes' => 60, 'category' => 'coiffure']);
        $this->day = '2026-12-08'; // mardi
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function book(array $over = [], ?string $role = null)
    {
        return $this->postJson('/api/public/reservations', array_merge([
            'service_id' => $this->cut->id, 'date' => $this->day, 'time' => '09:00', 'nom' => 'Kofi', 'tel' => '+228 90 11 22 33', 'promo_code' => 'PROMO1',
        ], $over));
    }

    public function test_slots_follow_hours_duration_and_bookings(): void
    {
        $r = $this->getJson("/api/public/slots?date={$this->day}&service_id={$this->cut->id}")->assertOk();
        $this->assertSame(['09:00', '09:30', '10:00', '10:30', '11:00'], array_column($r->json(), 'time'));
        $this->book()->assertCreated();
        $r = $this->getJson("/api/public/slots?date={$this->day}&service_id={$this->cut->id}")->json();
        $this->assertSame([true, true, false, false, false], array_column($r, 'unavailable'));

        $beard = Service::create(['name' => 'Barbe', 'slug' => 'barbe', 'duration_minutes' => 60]);
        $r = $this->getJson("/api/public/slots?date={$this->day}&service_id={$this->cut->id}&service_ids={$this->cut->id},{$beard->id}")->json();
        $this->assertSame(['09:00', '09:30', '10:00'], array_column($r, 'time')); // 2 h
        $this->getJson('/api/public/slots?date=2026-12-13&service_id='.$this->cut->id)->assertOk()->assertExactJson([]); // dimanche
        $this->getJson('/api/public/slots?date=2026-12-06&service_id='.$this->cut->id)->assertOk()->assertExactJson([]); // passé
        $this->getJson('/api/public/slots?date=bad&service_id=1')->assertStatus(422);
        $this->getJson("/api/public/slots?date={$this->day}&service_id=999")->assertStatus(422);
    }

    public function test_no_past_slots_today_and_closed_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:10:00'));
        $r = $this->getJson('/api/public/slots?date=2026-12-07&service_id='.$this->cut->id)->json();
        $this->assertSame(['10:30', '11:00'], array_column($r, 'time'));
        ClosedDay::create(['date' => $this->day, 'reason' => 'Férié']);
        $this->getJson("/api/public/slots?date={$this->day}&service_id={$this->cut->id}")->assertExactJson([]);
        $this->book()->assertStatus(422)->assertJsonValidationErrors('time');
    }

    public function test_public_reservation_nominal_and_refusals(): void
    {
        $this->book()->assertCreated()
            ->assertJsonPath('reservation.total_price', '3000')->assertJsonPath('reservation.status', 'pending')
            ->assertJsonPath('reservation.scheduled_at', "{$this->day} 09:00:00");
        $r = Reservation::first();
        $this->assertSame('90112233', $r->tel);
        $this->assertSame('PROMO1', $r->promo_code);
        $this->assertNull($r->user_id);

        $this->book(['time' => '09:30'])->assertStatus(422)->assertJsonValidationErrors('time'); // chevauche
        $this->book(['time' => '12:00'])->assertStatus(422); // hors horaires
        $this->book(['date' => '2026-12-06'])->assertStatus(422); // passé
        $this->book(['nom' => ''])->assertStatus(422)->assertJsonValidationErrors('nom');
        $this->book(['service_id' => 999])->assertStatus(422);
        $this->book(['time' => '10:00', 'total_price' => 1])->assertCreated();
        $this->assertSame(3000, (int) Reservation::orderByDesc('id')->first()->total_price);

        // Un rendez-vous annulé libère le créneau.
        $r->update(['status' => 'cancelled']);
        $this->book()->assertCreated();
    }

    public function test_reservation_linked_to_client_account_and_price_on_request(): void
    {
        $this->as('client');
        $this->book()->assertCreated();
        $this->assertNotNull(Reservation::first()->user_id);
        $free = Service::create(['name' => 'Devis', 'slug' => 'devis', 'duration_minutes' => 30]);
        $this->book(['service_id' => $free->id, 'time' => '11:00'])->assertCreated();
        $this->assertNull(Reservation::orderByDesc('id')->first()->total_price);
    }

    public function test_admin_reservations_list_filters_and_employee_today_only(): void
    {
        $mk = fn ($at, $nom, $status = 'pending') => Reservation::create(['service_id' => $this->cut->id, 'service_name' => 'Coupe', 'nom' => $nom, 'tel' => '90112233', 'scheduled_at' => $at, 'status' => $status, 'duration_minutes' => 60]);
        $today = $mk('2026-12-07 09:00:00', 'Aujourdhui');
        $tomorrow = $mk('2026-12-08 09:00:00', 'Demain', 'confirmed');

        $this->getJson('/api/admin/reservations')->assertStatus(401);
        $this->as('client')->getJson('/api/admin/reservations')->assertStatus(403);

        $this->as('employee');
        $this->getJson('/api/admin/reservations?from=2026-12-01&to=2026-12-31')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.nom', 'Aujourdhui');
        $this->getJson("/api/admin/reservations/{$tomorrow->id}")->assertStatus(403);
        $this->getJson("/api/admin/reservations/{$today->id}")->assertOk();
        $this->patchJson("/api/admin/reservations/{$tomorrow->id}", ['status' => 'confirmed'])->assertStatus(403);
        $this->patchJson("/api/admin/reservations/{$today->id}", ['date' => '2026-12-09'])->assertStatus(422);

        $admin = $this->makeUser('admin');
        \Laravel\Sanctum\Sanctum::actingAs($admin);
        $this->getJson('/api/admin/reservations')->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.nom', 'Aujourdhui');
        $this->getJson('/api/admin/reservations?order=desc')->assertJsonPath('data.0.nom', 'Demain');
        $this->getJson('/api/admin/reservations?status=confirmed')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/admin/reservations?search=demai')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/admin/reservations?search=1122')->assertJsonPath('meta.total', 2);
        $this->getJson('/api/admin/reservations?from=2026-12-08')->assertJsonPath('meta.total', 1);
    }

    public function test_admin_create_and_update_reservation_with_transitions(): void
    {
        $admin = $this->makeUser('admin');
        \Laravel\Sanctum\Sanctum::actingAs($admin);
        $id = $this->postJson('/api/admin/reservations', ['service_id' => $this->cut->id, 'date' => $this->day, 'time' => '14:00', 'nom' => 'Ama', 'tel' => '90 00 00 01', 'staff_id' => $admin->id])
            ->assertCreated()->assertJsonPath('status', 'confirmed')->assertJsonPath('staff_name', $admin->name)->assertJsonPath('total_price', '3000')->json('id');
        $this->postJson('/api/admin/reservations', ['service_id' => 999, 'date' => 'x'])->assertStatus(422);

        $this->patchJson("/api/admin/reservations/$id", ['date' => '2026-12-09', 'time' => '10:00', 'note' => ' à rappeler '])->assertOk()
            ->assertJsonPath('scheduled_at', '2026-12-09 10:00:00')->assertJsonPath('note', 'à rappeler');
        $this->patchJson("/api/admin/reservations/$id", ['status' => 'bogus'])->assertStatus(422);
        $this->patchJson("/api/admin/reservations/$id", ['status' => 'completed'])->assertOk();
        $this->patchJson("/api/admin/reservations/$id", ['status' => 'pending'])->assertStatus(422);
        $this->patchJson("/api/admin/reservations/$id", ['date' => '2026-12-10'])->assertStatus(422);

        $other = $this->makeUser('employee');
        \Laravel\Sanctum\Sanctum::actingAs($other);
        $mine = Reservation::create(['service_id' => $this->cut->id, 'service_name' => 'Coupe', 'nom' => 'X', 'tel' => '90112233', 'scheduled_at' => '2026-12-07 15:00:00', 'status' => 'pending']);
        $this->patchJson("/api/admin/reservations/{$mine->id}", ['staff_id' => $admin->id])->assertStatus(403);
        $this->patchJson("/api/admin/reservations/{$mine->id}", ['staff_id' => $other->id, 'status' => 'confirmed'])->assertOk()->assertJsonPath('staff_id', $other->id);
    }
}
