<?php
declare(strict_types=1);

namespace FileMagician\Modules\Files\Controllers;

use FileMagician\Core\Http\FileStream;
use FileMagician\Core\Storage\Database;
use FileMagician\Modules\Images\Services\Images;
use Throwable;
use finfo;

final class DownloadController
{
    public static function dispatch(): void
    {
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
        FileStream::send($file, $inline && str_starts_with($mime, 'video/'));
    }
}
