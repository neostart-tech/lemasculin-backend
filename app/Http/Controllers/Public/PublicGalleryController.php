<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Admin\GalleryPhotoController;
use App\Http\Controllers\Controller;
use App\Models\GalleryPhoto;
use Illuminate\Http\JsonResponse;

class PublicGalleryController extends Controller
{
    /** Photos visibles, dans l'ordre choisi par le gérant. */
    public function __invoke(): JsonResponse
    {
        $photos = GalleryPhoto::where('is_visible', true)->orderBy('position')->orderBy('id')->get()
            ->map(fn ($p) => GalleryPhotoController::present($p))->all();

        return response()->json(['data' => $photos]);
    }
}
