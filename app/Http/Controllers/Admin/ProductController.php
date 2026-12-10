<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Support\Api;
use App\Support\Fr;
use App\Support\ImageStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductController extends Controller
{
    /** Forme commune (admin et GET /stock). */
    public static function present(Product $p): array
    {
        return [
            'id' => $p->id, 'name' => $p->name, 'category' => $p->category, 'brand' => $p->brand,
            'description' => $p->description, 'sku' => $p->sku, 'current_stock' => (int) $p->current_stock,
            'unit_price' => Api::money($p->unit_price), 'is_active' => (bool) $p->is_active,
            'status' => $p->is_active ? 'actif' : 'masqué', 'image' => Api::fileUrl($p->image),
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $q = Product::query()->orderBy('name')->orderBy('id');
        if ($term = trim((string) $request->query('search', ''))) {
            $like = Api::like($term);
            $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('brand', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('category', 'like', $like));
        }
        if ($c = $request->query('category')) {
            $q->where('category', (string) $c);
        }
        match ($request->query('availability')) {
            'visible' => $q->where('is_active', true),
            'hidden' => $q->where('is_active', false),
            'out' => $q->where('is_active', true)->where('current_stock', '<=', 0),
            default => null,
        };

        return response()->json(Api::paginate($q, $request, fn ($p) => self::present($p), [], 10, 100));
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(self::present(Product::findOrFail($id)));
    }

    private function rules(bool $partial): array
    {
        $r = fn (array $rules) => $partial ? array_merge(['sometimes'], $rules) : $rules;

        return [
            'name' => $r(['required', 'string', 'max:150']),
            'category' => ['nullable', 'string', 'max:100'],
            'brand' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'unit_price' => $r(['required', 'numeric', 'min:0', 'max:100000000']),
            'current_stock' => $r(['required', 'integer', 'min:0', 'max:1000000']),
            'is_active' => ['sometimes', 'boolean'],
            'image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'remove_image' => ['sometimes', 'boolean'],
        ];
    }

    private const MESSAGES = [
        'name.required' => 'Le nom du produit est obligatoire.',
        'unit_price.required' => 'Le prix doit être un nombre égal ou supérieur à 0.',
        'unit_price.numeric' => 'Le prix doit être un nombre égal ou supérieur à 0.',
        'unit_price.min' => 'Le prix doit être un nombre égal ou supérieur à 0.',
        'current_stock.required' => 'Le stock doit être un nombre entier égal ou supérieur à 0.',
        'current_stock.integer' => 'Le stock doit être un nombre entier égal ou supérieur à 0.',
        'current_stock.min' => 'Le stock doit être un nombre entier égal ou supérieur à 0.',
    ];

    public function store(Request $request): JsonResponse
    {
        $d = Fr::validate($request, $this->rules(false), self::MESSAGES);

        $product = DB::transaction(function () use ($d, $request) {
            $p = Product::create([
                'name' => $d['name'], 'category' => $d['category'] ?? null, 'brand' => $d['brand'] ?? null,
                'description' => $d['description'] ?? null, 'unit_price' => (int) round((float) $d['unit_price']),
                'current_stock' => (int) $d['current_stock'], 'is_active' => Api::bool($d['is_active'] ?? null, true),
                'sku' => 'TMP-'.bin2hex(random_bytes(6)),
                'image' => $request->file('image') ? ImageStore::store($request->file('image'), 'products')['path'] : null,
            ]);
            $p->update(['sku' => 'SAB-'.str_pad((string) $p->id, 4, '0', STR_PAD_LEFT)]);

            return $p;
        });

        return response()->json(self::present($product->fresh()), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $product = Product::findOrFail($id);
        $d = Fr::validate($request, $this->rules(true), self::MESSAGES);

        foreach (['name', 'category', 'brand', 'description'] as $f) {
            if (array_key_exists($f, $d)) {
                $product->$f = $d[$f];
            }
        }
        if (array_key_exists('unit_price', $d)) {
            $product->unit_price = (int) round((float) $d['unit_price']);
        }
        if (array_key_exists('current_stock', $d)) {
            $product->current_stock = (int) $d['current_stock'];
        }
        if (array_key_exists('is_active', $d)) {
            $product->is_active = Api::bool($d['is_active']);
        }
        if ($file = $request->file('image')) {
            ImageStore::delete($product->image);
            $product->image = ImageStore::store($file, 'products')['path'];
        } elseif (Api::bool($d['remove_image'] ?? null)) {
            ImageStore::delete($product->image);
            $product->image = null;
        }
        $product->save();

        return response()->json(self::present($product));
    }

    public function stock(Request $request, int $id): JsonResponse
    {
        $product = Product::findOrFail($id);
        $d = Fr::validate($request, ['current_stock' => ['required', 'integer', 'min:0', 'max:1000000']], self::MESSAGES);
        $product->update(['current_stock' => (int) $d['current_stock']]);

        return response()->json(self::present($product));
    }

    public function destroy(int $id): JsonResponse
    {
        $product = Product::findOrFail($id);
        ImageStore::delete($product->image);
        $product->delete();

        return response()->json(null, 204);
    }
}
