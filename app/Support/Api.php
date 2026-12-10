<?php

namespace App\Support;

use Illuminate\Contracts\Database\Eloquent\Builder as EloquentContract;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Petits outils communs : pagination { data, meta }, montants, téléphones, URLs de fichiers. */
class Api
{
    /** Pagine une requête et renvoie { data, meta } avec le format attendu par le front. */
    public static function paginate($query, Request $request, callable $map, array $extraMeta = [], int $default = 20, int $max = 100): array
    {
        $per = max(1, min($max, (int) $request->query('per_page', $default)));
        $page = $query->paginate($per, ['*'], 'page', max(1, (int) $request->query('page', 1)));

        return [
            'data' => $page->getCollection()->map($map)->values()->all(),
            'meta' => array_merge([
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ], $extraMeta),
        ];
    }

    /** Montant FCFA en texte numérique (« 5000 »), ou null. */
    public static function money($value): ?string
    {
        return $value === null ? null : (string) (int) $value;
    }

    /** Numéro : on retire espaces, points, tirets ; l'indicatif du Togo (+228 / 00228) est ramené à 8 chiffres. */
    public static function phone(?string $value): string
    {
        $v = preg_replace('/[^\d+]/', '', (string) $value);
        $v = preg_replace('/^(\+|00)/', '', $v);
        if (str_starts_with($v, '228') && strlen($v) === 11) {
            $v = substr($v, 3);
        }

        return $v;
    }

    public static function fileUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }
        if (preg_match('#^https?://#', $path)) {
            return $path;
        }

        return url(Storage::disk('public')->url($path));
    }

    public static function day($value): ?string
    {
        return $value ? \Illuminate\Support\Carbon::parse($value)->format('Y-m-d') : null;
    }

    public static function iso($value): ?string
    {
        return $value ? \Illuminate\Support\Carbon::parse($value)->toIso8601String() : null;
    }

    /** Valeur booléenne tolérante (formulaires multipart : "1", "true", "on"). */
    public static function bool($value, bool $default = false): bool
    {
        if ($value === null) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /** Échappe % et _ pour un LIKE. */
    public static function like(string $term): string
    {
        return '%'.addcslashes(trim($term), '%_\\').'%';
    }
}
