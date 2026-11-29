<?php

namespace Fireball\CameraArchive;

use FBL\UpdateLock;

final class MediaResponse
{
    public static function privateHeaders(): void
    {
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        header('Cross-Origin-Resource-Policy: same-origin');
        header('X-Robots-Tag: noindex, nofollow');
    }

    /** A null result means the requested single range cannot be served. */
    public static function range(string $header, int $size): ?array
    {
        if ($size <= 0) {
            return null;
        }
        if ($header === '') {
            return [0, $size - 1];
        }
        if (!preg_match('/\Abytes=([0-9]*)-([0-9]*)\z/i', trim($header), $matches)
            || ($matches[1] === '' && $matches[2] === '')) {
            return null;
        }
        if ($matches[1] === '') {
            $length = (int)$matches[2];

            return $length > 0 ? [max(0, $size - $length), $size - 1] : null;
        }
        $from = (int)$matches[1];
        $to = $matches[2] === '' ? $size - 1 : min($size - 1, (int)$matches[2]);

        return $from <= $to ? [$from, $to] : null;
    }

    public static function send(string $path, string $filename, bool $download): never
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            response()->text('', 404);
        }
        $stat = fstat($file);
        if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] <= 0) {
            fclose($file);
            response()->text('', 404);
        }
        $size = $stat['size'];
        $head = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD';
        $header = $head || isset($_SERVER['HTTP_IF_RANGE']) ? '' : (string)($_SERVER['HTTP_RANGE'] ?? '');
        $range = self::range($header, $size);
        header('Accept-Ranges: bytes');
        if ($range === null) {
            fclose($file);
            header('Content-Range: bytes */' . $size);
            response()->text('', 416);
        }

        [$from, $to] = $range;
        if (fseek($file, $from) !== 0) {
            fclose($file);
            response()->text('', 500);
        }
        UpdateLock::stream(static function () use ($file, $filename, $download, $head, $header, $size, $from, $to): void {
            @ini_set('zlib.output_compression', '0');
            http_response_code($header !== '' ? 206 : 200);
            header('Content-Type: video/mp4');
            header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $filename . '"');
            header('Content-Length: ' . ($to - $from + 1));
            if ($header !== '') {
                header("Content-Range: bytes {$from}-{$to}/{$size}");
            }
            if (!$head) {
                $remaining = $to - $from + 1;
                while ($remaining > 0 && !connection_aborted()) {
                    $chunk = fread($file, min(262144, $remaining));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                    $remaining -= strlen($chunk);
                }
            }
            fclose($file);
        }, db());
    }
}
