<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Package;
use App\Services\PackageService;
use App\Support\Api;
use App\Support\Fcfa;
use App\Support\Fr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Forfaits : gérant seulement. Les abonnements déjà vendus gardent leur copie. */
class PackagesController extends Controller
{
    public function __construct(private PackageService $packages) {}

    public function index(Request $request): JsonResponse
    {
        $q = Package::query()->with('services:id,name')->orderByRaw('lower(name)');
        if (trim((string) $request->query('search')) !== '') {
            $q->where('name', 'like', Api::like($request->query('search')));
        }
        if ($request->query('availability') === 'visible') {
            $q->where('is_active', true);
        } elseif ($request->query('availability') === 'hidden') {
            $q->where('is_active', false);
        }

        return response()->json(Api::paginate($q, $request, fn ($p) => $this->packages->serialize($p), [], 10, 100));
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->packages->serialize(Package::findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $d = $this->validated($request, null);
        if (($d['show_on_site'] ?? false) && ! ($d['is_active'] ?? true)) {
            throw ValidationException::withMessages(['show_on_site' => ['Un forfait retiré de la vente ne peut pas être affiché sur le site.']]);
        }
        $p = DB::transaction(function () use ($d) {
            $p = Package::create([
                'name' => $d['name'], 'description' => $d['description'] ?? null, 'sessions' => $d['sessions'], 'validity_days' => $d['validity_days'],
                'price' => $d['price'] ?? null, 'is_active' => $d['is_active'] ?? true, 'show_on_site' => $d['show_on_site'] ?? false,
            ]);
            $p->services()->sync($d['service_ids']);

            return $p;
        });

        return response()->json($this->packages->serialize($p->fresh()), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $p = Package::findOrFail($id);
        $d = $this->validated($request, $p);
        DB::transaction(function () use ($p, $d) {
            $fill = collect($d)->only(['name', 'description', 'sessions', 'validity_days', 'price', 'is_active', 'show_on_site'])->all();
            $active = $fill['is_active'] ?? $p->is_active;
            if (! $active) {
                $fill['show_on_site'] = false; // retirer de la vente = retirer du site
            }
            $p->update($fill);
            if (array_key_exists('service_ids', $d)) {
                $p->services()->sync($d['service_ids']);
            }
        });

        return response()->json($this->packages->serialize($p->fresh()));
    }

    public function destroy(int $id): JsonResponse
    {
        Package::findOrFail($id)->delete();

        return response()->json(null, 204);
    }

    private function validated(Request $request, ?Package $p): array
    {
        $req = $p ? 'sometimes' : 'required';
        if ($request->has('price')) {
            $raw = $request->input('price');
            $parsed = ($raw === null || trim((string) $raw) === '') ? null : Fcfa::parse($raw);
            if ($raw !== null && trim((string) $raw) !== '' && $parsed === null) {
                throw ValidationException::withMessages(['price' => ['Le prix doit être un nombre entier, sans virgule. Exemple : 45000.']]);
            }
            if ($parsed !== null && ($parsed < 1 || $parsed > Fcfa::MAX)) {
                throw ValidationException::withMessages(['price' => [$parsed < 1 ? 'Le prix doit être supérieur à 0. Laissez vide si vous ne le connaissez pas encore.' : 'Ce prix est trop grand. Vérifiez-le.']]);
            }
            $request->merge(['price' => $parsed]);
        }
        foreach (['is_active', 'show_on_site'] as $k) {
            if ($request->has($k)) {
                $request->merge([$k => Api::bool($request->input($k))]);
            }
        }
        $d = Fr::validate($request, [
            'name' => [$req, 'string', 'min:2', 'max:80'],
            'description' => ['nullable', 'string', 'max:200'],
            'service_ids' => [$req, 'array', 'min:1'],
            'service_ids.*' => ['integer', 'distinct', Rule::exists('services', 'id')],
            'sessions' => [$req, 'integer', 'between:1,100'],
            'validity_days' => [$req, 'integer', 'between:1,730'],
            'price' => ['nullable'],
            'is_active' => ['sometimes', 'boolean'],
            'show_on_site' => ['sometimes', 'boolean'],
        ], [
            'name.required' => 'Donnez un nom au forfait.', 'name.min' => 'Ce nom est trop court.', 'name.max' => 'Ce nom est trop long (80 caractères au maximum).',
            'description.max' => 'Ce texte est trop long (200 caractères au maximum).',
            'service_ids.required' => 'Choisissez au moins un soin.', 'service_ids.min' => 'Choisissez au moins un soin.', 'service_ids.*.exists' => 'Un des soins choisis n’existe plus.',
            'sessions.between' => 'Le nombre de séances est un nombre entier de 1 à 100.', 'sessions.required' => 'Indiquez le nombre de séances.',
            'validity_days.between' => 'La durée est un nombre entier de jours, de 1 à 730.', 'validity_days.required' => 'Indiquez la durée de validité, en jours.',
        ]);
        if (isset($d['name']) && Package::whereRaw('lower(name) = ?', [mb_strtolower(trim($d['name']))])->when($p, fn ($q) => $q->where('id', '!=', $p->id))->exists()) {
            throw ValidationException::withMessages(['name' => ['Un forfait porte déjà ce nom.']]);
        }
        if (isset($d['name'])) {
            $d['name'] = trim($d['name']);
        }
        if (array_key_exists('description', $d)) {
            $d['description'] = trim((string) $d['description']);
        }
        if (isset($d['service_ids'])) {
            $d['service_ids'] = array_values(array_unique(array_map('intval', $d['service_ids'])));
        }

        return $d;
    }
}
