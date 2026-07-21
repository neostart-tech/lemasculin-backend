<?php

namespace Tests\Unit;

use App\Models\Salon;
use App\Services\CurrentSalon;
use LogicException;
use PHPUnit\Framework\TestCase;

class CurrentSalonTest extends TestCase
{
    public function test_it_stores_the_current_salon_without_serializing_it(): void
    {
        $salon = new Salon(['name' => 'Salon 2', 'slug' => 'salon-2']);
        $salon->setAttribute('id', 2);

        $context = new CurrentSalon();
        $context->set($salon);

        $this->assertSame($salon, $context->get());
        $this->assertSame(2, $context->id());
    }

    public function test_get_throws_when_no_salon_has_been_resolved(): void
    {
        $this->expectException(LogicException::class);

        (new CurrentSalon())->get();
    }
}
