<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class PublicReservationConcurrencyGuardTest extends TestCase
{
    public function test_booking_is_transactional_and_locks_employee_rows(): void
    {
        $booking = file_get_contents(
            dirname(__DIR__, 2)
            .'/app/Services/PublicReservationBookingService.php'
        );

        $availability = file_get_contents(
            dirname(__DIR__, 2)
            .'/app/Services/EmployeeAvailabilityService.php'
        );

        $this->assertStringContainsString(
            'DB::transaction(',
            $booking
        );

        $this->assertStringContainsString(
            'lockAvailableEmployee(',
            $booking
        );

        $this->assertStringContainsString(
            'DB::transactionLevel()',
            $availability
        );

        $this->assertStringContainsString(
            '->lockForUpdate()',
            $availability
        );
    }

    public function test_controller_no_longer_creates_fallback_employee(): void
    {
        $controller = file_get_contents(
            dirname(__DIR__, 2)
            .'/app/Http/Controllers/PublicReservationController.php'
        );

        $this->assertStringContainsString(
            'PublicReservationBookingService',
            $controller
        );

        $this->assertStringNotContainsString(
            'Employee::create(',
            $controller
        );

        $this->assertStringNotContainsString(
            'defaultEmployeePhone',
            $controller
        );
    }
}
