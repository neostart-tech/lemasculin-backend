<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Media;
use App\Support\Api;
use App\Support\ImageStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Bibliothèque d'images : le front envoie `image`, reçoit { id, url, width, height, variants }. */
class MediaController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $request->validate(
            ['image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120']],
            ['image.required' => 'Choisissez une photo.', 'image.mimes' => 'La photo doit être au format JPG, PNG ou WebP.', 'image.max' => 'La photo ne doit pas dépasser 5 Mo.', 'image.file' => 'Le fichier envoyé est illisible.']
        );
        $stored = ImageStore::store($request->file('image'), 'media');
        $media = Media::create($stored);

        return response()->json(self::present($media), 201);
    }

    public static function present(Media $media): array
    {
        $info = pathinfo($media->path);
        $variants = [];
        foreach (ImageStore::WIDTHS as $w) {
            $p = "{$info['dirname']}/{$info['filename']}-{$w}w.{$info['extension']}";
            if ($media->width > $w && Storage::disk('public')->exists($p)) {
                $variants[] = ['width' => $w, 'url' => Api::fileUrl($p)];
            }
        }

        return ['id' => $media->id, 'url' => Api::fileUrl($media->path), 'width' => $media->width, 'height' => $media->height, 'variants' => $variants];
    }
}
