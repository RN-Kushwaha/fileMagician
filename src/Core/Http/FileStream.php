<?php
declare(strict_types=1);

namespace FileMagician\Core\Http;

/** Stream a verified local file, including single byte ranges for video seeking. */
final class FileStream
{
    public static function send(string $file, bool $video): void
    {
        $size = filesize($file);
        if ($video && $size !== false) {
            header('Accept-Ranges: bytes');
            if (preg_match('/^bytes=(\d*)-(\d*)$/', $_SERVER['HTTP_RANGE'] ?? '', $range)
                && ($range[1] !== '' || $range[2] !== '')) {
                $start = $range[1] === '' ? max(0, $size - (int) $range[2]) : (int) $range[1];
                $end = $range[1] === '' || $range[2] === '' ? $size - 1 : min($size - 1, (int) $range[2]);
                if ($start > $end) {
                    httpResCode(416);
                    header('Content-Range: bytes */' . $size);
                    exit;
                }
                $stream = fopen($file, 'rb');
                if ($stream === false || fseek($stream, $start) !== 0) {
                    if (is_resource($stream)) fclose($stream);
                    httpResCode(500);
                    exit;
                }
                $remaining = $end - $start + 1;
                httpResCode(206);
                header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
                header('Content-Length: ' . $remaining);
                while ($remaining > 0 && !connection_aborted()) {
                    $chunk = fread($stream, min(65536, $remaining));
                    if ($chunk === false || $chunk === '') break;
                    echo $chunk;
                    $remaining -= strlen($chunk);
                }
                fclose($stream);
                exit;
            }
        }
        if ($size !== false) header('Content-Length: ' . $size);
        readfile($file);
    }
}
