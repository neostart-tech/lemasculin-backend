<?php

namespace App\Support;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

final class PhoneNormalizer
{
    public static function normalize(
        ?string $phone,
        ?string $region = null
    ): string {
        $value = trim((string) $phone);

        if ($value === '') {
            return '';
        }

        /*
         * libphonenumber accepte les vanity numbers en transformant
         * implicitement les lettres en chiffres de clavier. Les identités
         * d'authentification ne doivent pas dépendre de cette conversion.
         */
        if (preg_match('/[A-Za-z]/', $value) === 1) {
            return '';
        }

        $international = str_starts_with($value, '+')
            || str_starts_with($value, '00');

        if (str_starts_with($value, '00')) {
            $value = '+'.substr($value, 2);
        }

        $phoneUtil = PhoneNumberUtil::getInstance();

        $normalizedRegion = self::normalizeRegion(
            $region,
            $phoneUtil
        );

        if (!$international && $normalizedRegion === null) {
            return '';
        }

        try {
            /*
             * Un numéro international explicite porte déjà son contexte
             * pays et ne doit pas dépendre de la région fournie.
             */
            $parsed = $phoneUtil->parse(
                $value,
                $international
                    ? null
                    : $normalizedRegion
            );
        } catch (NumberParseException) {
            return '';
        }

        if (
            $international
                ? !$phoneUtil->isValidNumber($parsed)
                : !$phoneUtil->isValidNumberForRegion(
                    $parsed,
                    $normalizedRegion
                )
        ) {
            return '';
        }

        return $phoneUtil->format(
            $parsed,
            PhoneNumberFormat::E164
        );
    }

    private static function normalizeRegion(
        ?string $region,
        PhoneNumberUtil $phoneUtil
    ): ?string {
        if ($region === null) {
            return null;
        }

        $normalized = strtoupper(trim($region));

        if ($normalized === '') {
            return null;
        }

        if (
            !in_array(
                $normalized,
                $phoneUtil->getSupportedRegions(),
                true
            )
        ) {
            return null;
        }

        return $normalized;
    }

    private function __construct()
    {
    }
}
