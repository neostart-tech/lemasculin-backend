<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * PHP ne lit pas le corps multipart des requêtes PUT/PATCH : les champs et fichiers arrivent vides.
 * Le front envoie les photos en PATCH multipart ; on lit donc le corps à la main.
 */
class ParseMultipartBody
{
    public function handle(Request $request, Closure $next)
    {
        if (in_array($request->method(), ['PUT', 'PATCH', 'DELETE'], true)
            && str_starts_with((string) $request->header('Content-Type'), 'multipart/form-data')
            && empty($_POST) && empty($_FILES)) {
            $this->parse($request);
        }

        return $next($request);
    }

    private function parse(Request $request): void
    {
        if (! preg_match('/boundary="?([^";]+)"?/i', (string) $request->header('Content-Type'), $m)) {
            return;
        }
        $body = $request->getContent();
        $fields = [];
        $files = [];

        foreach (explode('--'.$m[1], $body) as $part) {
            $part = ltrim($part, "\r\n");
            if ($part === '' || str_starts_with($part, '--')) {
                continue;
            }
            $split = strpos($part, "\r\n\r\n");
            if ($split === false) {
                continue;
            }
            $headers = substr($part, 0, $split);
            $content = substr($part, $split + 4);
            if (str_ends_with($content, "\r\n")) {
                $content = substr($content, 0, -2);
            }
            if (! preg_match('/name="([^"]*)"/i', $headers, $n)) {
                continue;
            }
            $name = $n[1];

            if (preg_match('/filename="([^"]*)"/i', $headers, $f) && $f[1] !== '') {
                $tmp = tempnam(sys_get_temp_dir(), 'mp');
                file_put_contents($tmp, $content);
                $mime = preg_match('/Content-Type:\s*([^\r\n]+)/i', $headers, $c) ? trim($c[1]) : 'application/octet-stream';
                $this->assign($files, $name, new UploadedFile($tmp, $f[1], $mime, UPLOAD_ERR_OK, true));
            } else {
                $this->assign($fields, $name, $content);
            }
        }

        // Comme ConvertEmptyStringsToNull (qui est passé avant nous) : un champ vide devient null (ex. prix vide = « Tarif sur demande »).
        array_walk_recursive($fields, function (&$value) {
            if (is_string($value)) {
                $value = trim($value);
                $value = $value === '' ? null : $value;
            }
        });
        $request->request->add($fields);
        foreach ($files as $key => $file) {
            $request->files->set($key, $file);
        }
    }

    private function assign(array &$target, string $name, $value): void
    {
        parse_str(urlencode($name).'=1', $shape);
        $key = array_key_first($shape);
        if (is_array($shape[$key])) {
            // champs « styles[] » / « service_ids[0] »
            $target[$key] = $target[$key] ?? [];
            $target[$key][] = $value;
        } else {
            $target[$key] = $value;
        }
    }
}
