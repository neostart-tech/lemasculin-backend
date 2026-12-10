<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\GalleryPhoto;
use App\Models\Media;
use App\Support\Api;
use App\Support\ImageStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class GalleryPhotoController extends Controller
{
    public const STYLES = ['coupe', 'barbe', 'rasage', 'soin'];

    public function index(): JsonResponse
    {
        return response()->json(['data' => GalleryPhoto::orderBy('position')->orderBy('id')->get()->map(fn ($p) => self::present($p))->all()]);
    }

    /** Ajout : soit `media_id` (envoi préalable via /admin/media), soit `file` directement. La photo prend la dernière place. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'media_id' => ['nullable', 'integer', 'exists:media,id', 'required_without:file'],
            'file' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'required_without:media_id'],
            'alt' => ['required', 'string', 'min:3', 'max:160'],
            'styles' => ['nullable', 'array'],
            'styles.*' => ['string', Rule::in(self::STYLES)],
            'is_visible' => ['nullable'],
        ], [
            'media_id.required_without' => 'Choisissez une photo.', 'media_id.exists' => 'Cette photo n’existe plus, envoyez-la à nouveau.',
            'file.required_without' => 'Choisissez une photo.', 'file.mimes' => 'La photo doit être au format JPG, PNG ou WebP.', 'file.max' => 'La photo ne doit pas dépasser 5 Mo.',
            'alt.required' => 'Décrivez la photo en quelques mots.', 'alt.min' => 'Cette description est trop courte.', 'alt.max' => 'La description ne peut pas dépasser 160 caractères.',
            'styles.*.in' => 'Un des styles choisis n’existe pas.',
        ]);

        $photo = DB::transaction(function () use ($request, $data) {
            if ($request->hasFile('file')) {
                $img = ImageStore::store($request->file('file'), 'gallery');
            } else {
                $media = Media::findOrFail($data['media_id']);
                $img = ['path' => $media->path, 'width' => $media->width, 'height' => $media->height];
                $media->delete(); // le fichier appartient désormais à la photo
            }

            return GalleryPhoto::create([
                'path' => $img['path'], 'width' => $img['width'], 'height' => $img['height'],
                'alt' => strip_tags($data['alt']),
                'styles' => array_values(array_unique($data['styles'] ?? [])),
                'is_visible' => Api::bool($request->input('is_visible'), true),
                'position' => (int) GalleryPhoto::max('position') + 1,
            ]);
        });

        return response()->json(self::present($photo), 201);
    }

    /** Modification ; `position` déplace la photo et renumérote les autres de 1 à N. */
    public function update(Request $request, int $id): JsonResponse
    {
        $photo = GalleryPhoto::findOrFail($id);
        $data = $request->validate([
            'alt' => ['sometimes', 'required', 'string', 'min:3', 'max:160'],
            'styles' => ['sometimes', 'nullable', 'array'],
            'styles.*' => ['string', Rule::in(self::STYLES)],
            'is_visible' => ['sometimes'],
            'position' => ['sometimes', 'integer', 'min:1'],
        ], [
            'alt.required' => 'Décrivez la photo en quelques mots.', 'alt.min' => 'Cette description est trop courte.', 'alt.max' => 'La description ne peut pas dépasser 160 caractères.',
            'styles.*.in' => 'Un des styles choisis n’existe pas.',
        ]);

        DB::transaction(function () use ($photo, $data, $request) {
            if (array_key_exists('alt', $data)) {
                $photo->alt = strip_tags($data['alt']);
            }
            if (array_key_exists('styles', $data)) {
                $photo->styles = array_values(array_unique($data['styles'] ?? []));
            }
            if ($request->has('is_visible')) {
                $photo->is_visible = Api::bool($request->input('is_visible'), true);
            }
            $photo->save();

            if (isset($data['position'])) {
                $others = GalleryPhoto::where('id', '!=', $photo->id)->orderBy('position')->orderBy('id')->pluck('id')->all();
                array_splice($others, min($data['position'], count($others) + 1) - 1, 0, [$photo->id]);
                foreach ($others as $i => $pid) {
                    GalleryPhoto::where('id', $pid)->update(['position' => $i + 1]);
                }
            }
        });

        return response()->json(self::present($photo->fresh()));
    }

    public function destroy(int $id): JsonResponse
    {
        $photo = GalleryPhoto::findOrFail($id);
        DB::transaction(function () use ($photo) {
            $photo->delete();
            foreach (GalleryPhoto::orderBy('position')->orderBy('id')->pluck('id') as $i => $pid) {
                GalleryPhoto::where('id', $pid)->update(['position' => $i + 1]);
            }
        });
        ImageStore::delete($photo->path);

        return response()->json(null, 204);
    }

    public static function present(GalleryPhoto $p): array
    {
        return [
            'id' => $p->id, 'src' => Api::fileUrl($p->path), 'srcset' => ImageStore::srcset($p->path, (int) $p->width),
            'width' => (int) $p->width, 'height' => (int) $p->height, 'alt' => $p->alt,
            'styles' => $p->styles ?? [], 'position' => (int) $p->position, 'is_visible' => (bool) $p->is_visible,
        ];
    }
}
