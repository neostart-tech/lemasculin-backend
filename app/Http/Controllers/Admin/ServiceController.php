<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Support\Api;
use App\Support\Fr;
use App\Support\ImageStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ServiceController extends Controller
{
    public const CATEGORIES = ['coiffure', 'barbe', 'visage', 'forfait'];

    public static function present(Service $s): array
    {
        return [
            'id' => $s->id, 'name' => $s->name, 'slug' => $s->slug, 'description' => (string) $s->description,
            'price' => Api::money($s->price), 'duration_minutes' => (int) $s->duration_minutes, 'category' => $s->category,
            'featured' => (bool) $s->featured, 'is_active' => (bool) $s->is_active, 'image' => Api::fileUrl($s->image),
            'image_alt' => $s->image_alt, 'image_position' => $s->image_position, 'position' => (int) $s->position,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $q = Service::query()->orderBy('position')->orderBy('name');
        if ($term = trim((string) $request->query('search', ''))) {
            $q->where(fn ($w) => $w->where('name', 'like', Api::like($term))->orWhere('description', 'like', Api::like($term)));
        }
        if ($c = $request->query('category')) {
            $q->where('category', (string) $c);
        }
        match ($request->query('availability')) {
            'visible' => $q->where('is_active', true),
            'hidden' => $q->where('is_active', false),
            default => null,
        };

        return response()->json(Api::paginate($q, $request, fn ($s) => self::present($s), [], 10, 100));
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(self::present(Service::findOrFail($id)));
    }

    private function rules(bool $partial): array
    {
        $r = fn (array $rules) => $partial ? array_merge(['sometimes'], $rules) : $rules;

        return [
            'name' => $r(['required', 'string', 'max:120']),
            'description' => $r(['required', 'string', 'max:1000']),
            'category' => $r(['required', 'in:'.implode(',', self::CATEGORIES)]),
            'price' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:100000000'],
            'duration_minutes' => $r(['required', 'integer', 'min:5', 'max:600']),
            'position' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'featured' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'image_alt' => ['sometimes', 'nullable', 'string', 'max:200'],
            'image_position' => ['sometimes', 'nullable', 'regex:/^\d{1,3}% \d{1,3}%$/'],
            'image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'remove_image' => ['sometimes', 'boolean'],
        ];
    }

    private const MESSAGES = [
        'name.required' => 'Le nom du soin est obligatoire.',
        'description.required' => 'La description est obligatoire (une ou deux phrases).',
        'category.required' => 'Choisissez une catégorie.',
        'category.in' => 'Choisissez une catégorie.',
        'price.numeric' => 'Indiquez un prix supérieur à 0, ou laissez vide pour « Tarif sur demande ».',
        'price.gt' => 'Indiquez un prix supérieur à 0, ou laissez vide pour « Tarif sur demande ».',
        'duration_minutes.required' => 'La durée doit être un nombre entier de minutes, entre 5 et 600.',
        'duration_minutes.integer' => 'La durée doit être un nombre entier de minutes, entre 5 et 600.',
        'duration_minutes.min' => 'La durée doit être un nombre entier de minutes, entre 5 et 600.',
        'duration_minutes.max' => 'La durée doit être un nombre entier de minutes, entre 5 et 600.',
        'position.min' => 'L’ordre d’affichage doit être un nombre entier supérieur ou égal à 1.',
        'image_position.regex' => 'Le cadrage de la photo est invalide.',
    ];

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'soin';
        $slug = $base;
        for ($n = 2; Service::where('slug', $slug)->exists(); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }

    public function store(Request $request): JsonResponse
    {
        $d = Fr::validate($request, $this->rules(false), self::MESSAGES);
        $service = Service::create([
            'name' => $d['name'], 'slug' => $this->uniqueSlug($d['name']), 'description' => $d['description'],
            'category' => $d['category'], 'price' => isset($d['price']) ? (int) round((float) $d['price']) : null,
            'duration_minutes' => (int) $d['duration_minutes'],
            'position' => (int) ($d['position'] ?? (Service::max('position') + 1)),
            'featured' => Api::bool($d['featured'] ?? null), 'is_active' => Api::bool($d['is_active'] ?? null, true),
            'image_alt' => $d['image_alt'] ?? null, 'image_position' => $d['image_position'] ?? null,
            'image' => $request->file('image') ? ImageStore::store($request->file('image'), 'services')['path'] : null,
        ]);

        return response()->json(self::present($service), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $service = Service::findOrFail($id);
        $d = Fr::validate($request, $this->rules(true), self::MESSAGES);

        foreach (['name', 'description', 'category', 'image_alt', 'image_position'] as $f) {
            if (array_key_exists($f, $d)) {
                $service->$f = $d[$f];
            }
        }
        if (array_key_exists('price', $d)) {
            $service->price = $d['price'] === null ? null : (int) round((float) $d['price']);
        }
        foreach (['duration_minutes', 'position'] as $f) {
            if (array_key_exists($f, $d)) {
                $service->$f = (int) $d[$f];
            }
        }
        foreach (['featured', 'is_active'] as $f) {
            if (array_key_exists($f, $d)) {
                $service->$f = Api::bool($d[$f]);
            }
        }
        if ($file = $request->file('image')) {
            ImageStore::delete($service->image);
            $service->image = ImageStore::store($file, 'services')['path'];
        } elseif (Api::bool($d['remove_image'] ?? null)) {
            ImageStore::delete($service->image);
            $service->image = null;
        }
        $service->save();

        return response()->json(self::present($service));
    }

    public function destroy(int $id): JsonResponse
    {
        $service = Service::findOrFail($id);
        ImageStore::delete($service->image);
        $service->delete();

        return response()->json(null, 204);
    }
}
