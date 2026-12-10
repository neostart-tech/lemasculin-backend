<?php

namespace App\Support;

/** Montants FCFA saisis : « 15 000 », « 15000 » ou 15000 → entier ; null si ce n'est pas un entier valide. */
class Fcfa
{
    public const MAX = 10_000_000;

    public static function parse($value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (! is_string($value) && ! is_float($value)) {
            return null;
        }
        $compact = preg_replace('/[\s\x{00A0}\x{202F}]/u', '', (string) $value);

        return preg_match('/^\d{1,9}$/', $compact) ? (int) $compact : null;
    }
}
