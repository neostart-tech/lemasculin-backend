<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Enregistre une image (jpg, png, webp) sur le disque public et fabrique des versions réduites avec GD (si disponible). */
class ImageStore
{
    public const WIDTHS = [480, 960];

    /** @return array{path:string,width:int,height:int} */
    public static function store(UploadedFile $file, string $dir): array
    {
        $ext = match ($file->getMimeType()) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
        $name = Str::random(24);
        $path = "{$dir}/{$name}.{$ext}";
        Storage::disk('public')->putFileAs($dir, $file, "{$name}.{$ext}");
        [$w, $h] = @getimagesize($file->getRealPath()) ?: [0, 0];

        if (function_exists('imagecreatefromstring') && $w > 0) {
            foreach (self::WIDTHS as $target) {
                if ($w > $target) {
                    self::variant($file->getRealPath(), $dir, $name, $ext, $target, $w, $h);
                }
            }
        }

        return ['path' => $path, 'width' => (int) $w, 'height' => (int) $h];
    }

    private static function variant(string $src, string $dir, string $name, string $ext, int $target, int $w, int $h): void
    {
        $img = @imagecreatefromstring((string) file_get_contents($src));
        if (! $img) {
            return;
        }
        $th = (int) round($h * $target / $w);
        $out = imagecreatetruecolor($target, $th);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagecopyresampled($out, $img, 0, 0, 0, 0, $target, $th, $w, $h);
        ob_start();
        match ($ext) {
            'png' => imagepng($out),
            'webp' => function_exists('imagewebp') ? imagewebp($out, null, 82) : imagejpeg($out, null, 82),
            default => imagejpeg($out, null, 82),
        };
        $data = ob_get_clean();
        Storage::disk('public')->put("{$dir}/{$name}-{$target}w.{$ext}", $data);
    }

    /** « url 480w, url 960w, url 1920w » pour la balise img du front. */
    public static function srcset(string $path, int $width): string
    {
        $info = pathinfo($path);
        $parts = [];
        foreach (self::WIDTHS as $target) {
            $variant = "{$info['dirname']}/{$info['filename']}-{$target}w.{$info['extension']}";
            if ($width > $target && Storage::disk('public')->exists($variant)) {
                $parts[] = Api::fileUrl($variant)." {$target}w";
            }
        }
        $parts[] = Api::fileUrl($path).($width ? " {$width}w" : '');

        return implode(', ', $parts);
    }

    public static function delete(?string $path): void
    {
        if (! $path || preg_match('#^https?://#', $path)) {
            return;
        }
        $info = pathinfo($path);
        $disk = Storage::disk('public');
        $disk->delete($path);
        foreach (self::WIDTHS as $target) {
            $disk->delete("{$info['dirname']}/{$info['filename']}-{$target}w.{$info['extension']}");
        }
    }
}
