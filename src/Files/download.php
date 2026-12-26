<?php
declare(strict_types=1);

/**
 * Stream an authenticated workspace file or thumbnail. Release the session lock before
 * streaming and limit inline previews to supported media and PDFs.
 */
if (!defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}
use FileMagician\Images\Images;
use FileMagician\Storage\Database;

session_write_close();
try {
    $file = workspace()->file($_GET['id'] ?? '');
} catch (Throwable) {
    Database::log('download', '', 404);
    httpResCode(404);
    exit;
}
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'self'");
$image = Images::inspect($file);
if ($image && isset($_GET['thumbnail'])) {
    Images::thumbnail($file, $image);
    exit;
}
$mime = $image['mime'] ?? (new finfo(FILEINFO_MIME_TYPE))->file($file);
$inline = isset($_GET['preview']) && ($image || $mime === 'application/pdf'
    || str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/'));
Database::log($inline ? 'preview' : 'download', $_GET['id']);
header('Content-Type: ' . ($inline ? $mime : 'application/octet-stream'));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode(basename($file)));
$size = filesize($file);
if ($inline && str_starts_with($mime, 'video/') && $size !== false) {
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
