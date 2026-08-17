<?php

namespace Tests;

use App\Models\ClientCategory;
use App\Models\Salon;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Compatibility shim for historical test fixtures only.
         *
         * Production code must always provide ClientCategory::salon_id.
         * Many pre-existing PHPUnit fixtures were written while categories
         * were global and still call firstOrCreate(['name' => 'Standard']).
         * Assigning the historical/default salon only when such a test creates
         * a row keeps those characterization tests meaningful without
         * weakening the production NOT NULL schema.
         */
        ClientCategory::creating(
            static function (ClientCategory $category): void {
                if ($category->salon_id !== null) {
                    return;
                }

                $salonId = Salon::query()
                    ->where(
                        'slug',
                        (string) config(
                            'salons.default_slug',
                            'le-masculin'
                        )
                    )
                    ->value('id')
                    ?? Salon::query()
                        ->where('is_default', true)
                        ->orderBy('id')
                        ->value('id')
                    ?? Salon::query()
                        ->orderBy('id')
                        ->value('id');

                if ($salonId !== null) {
                    $category->salon_id = (int) $salonId;
                }
            }
        );
    }
}
