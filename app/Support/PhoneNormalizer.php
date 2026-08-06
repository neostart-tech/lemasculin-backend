<?php

namespace App\Support;

final class PhoneNormalizer
{
    public static function normalize(
        ?string $phone
    ): string {
        $value = trim((string) $phone);

        if ($value === '') {
            return '';
        }

        $international = str_starts_with($value, '+')
            || str_starts_with($value, '00');

        $digits = preg_replace('/\D+/', '', $value);

        if (!is_string($digits) || $digits === '') {
            return '';
        }

        if (str_starts_with($value, '00')) {
            $digits = substr($digits, 2);
        }

        return $international
            ? '+'.$digits
            : $digits;
    }

    private function __construct()
    {
    }
}
