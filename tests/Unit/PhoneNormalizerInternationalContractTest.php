<?php

namespace Tests\Unit;

use App\Support\PhoneNormalizer;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use PHPUnit\Framework\TestCase;

class PhoneNormalizerInternationalContractTest extends TestCase
{
    public function test_togo_international_number_is_canonical_e164(): void
    {
        $this->assertInternationalRegion('TG');
    }

    public function test_france_international_number_is_canonical_e164(): void
    {
        $this->assertInternationalRegion('FR');
    }

    public function test_united_states_international_number_is_canonical_e164(): void
    {
        $this->assertInternationalRegion('US');
    }

    public function test_united_kingdom_international_number_is_canonical_e164(): void
    {
        $this->assertInternationalRegion('GB');
    }

    public function test_cote_divoire_international_number_is_canonical_e164(): void
    {
        $this->assertInternationalRegion('CI');
    }

    public function test_senegal_international_number_is_canonical_e164(): void
    {
        $this->assertInternationalRegion('SN');
    }

    public function test_national_number_requires_explicit_region(): void
    {
        [$national] = $this->example('FR');

        $this->assertSame(
            '',
            PhoneNormalizer::normalize($national)
        );
    }

    public function test_national_number_uses_explicit_region(): void
    {
        [$national, $e164] = $this->example('FR');

        $this->assertSame(
            $e164,
            PhoneNormalizer::normalize(
                $national,
                'FR'
            )
        );
    }

    public function test_region_is_case_insensitive(): void
    {
        [$national, $e164] = $this->example('TG');

        $this->assertSame(
            $e164,
            PhoneNormalizer::normalize(
                $national,
                'tg'
            )
        );
    }

    public function test_unknown_region_is_rejected(): void
    {
        [$national] = $this->example('FR');

        $this->assertSame(
            '',
            PhoneNormalizer::normalize(
                $national,
                'XX'
            )
        );
    }

    public function test_double_zero_international_prefix_becomes_e164(): void
    {
        [, $e164] = $this->example('GB');

        $doubleZero = '00'.substr($e164, 1);

        $this->assertSame(
            $e164,
            PhoneNormalizer::normalize(
                $doubleZero
            )
        );
    }

    public function test_explicit_international_number_does_not_depend_on_region(): void
    {
        [, $e164] = $this->example('FR');

        $this->assertSame(
            $e164,
            PhoneNormalizer::normalize(
                $e164,
                'TG'
            )
        );
    }

    public function test_invalid_international_number_is_rejected(): void
    {
        $this->assertSame(
            '',
            PhoneNormalizer::normalize(
                '+999123456789'
            )
        );
    }

    public function test_impossible_short_number_is_rejected(): void
    {
        $this->assertSame(
            '',
            PhoneNormalizer::normalize(
                '12',
                'TG'
            )
        );
    }

    public function test_alphabetic_vanity_input_is_rejected(): void
    {
        $this->assertSame(
            '',
            PhoneNormalizer::normalize(
                '1-800-FLOWERS',
                'US'
            )
        );
    }

    public function test_empty_input_remains_empty(): void
    {
        $this->assertSame(
            '',
            PhoneNormalizer::normalize(null)
        );

        $this->assertSame(
            '',
            PhoneNormalizer::normalize('   ')
        );
    }

    private function assertInternationalRegion(
        string $region
    ): void {
        [, $e164, $international] =
            $this->example($region);

        $this->assertSame(
            $e164,
            PhoneNormalizer::normalize(
                $international
            ),
            "International normalization failed for {$region}."
        );
    }

    private function example(
        string $region
    ): array {
        $util = PhoneNumberUtil::getInstance();

        $example = $util->getExampleNumber($region);

        $this->assertNotNull(
            $example,
            "No libphonenumber example available for {$region}."
        );

        $this->assertTrue(
            $util->isValidNumberForRegion(
                $example,
                $region
            ),
            "Library example is not valid for {$region}."
        );

        return [
            $util->format(
                $example,
                PhoneNumberFormat::NATIONAL
            ),
            $util->format(
                $example,
                PhoneNumberFormat::E164
            ),
            $util->format(
                $example,
                PhoneNumberFormat::INTERNATIONAL
            ),
        ];
    }
}
