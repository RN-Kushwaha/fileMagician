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
    http_response_code(404);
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
header('Content-Length: ' . filesize($file));
readfile($file);
