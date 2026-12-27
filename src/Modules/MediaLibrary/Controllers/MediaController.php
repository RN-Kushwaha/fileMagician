<?php
declare(strict_types=1);

namespace FileMagician\Modules\MediaLibrary\Controllers;

use FileMagician\Modules\MediaLibrary\Services\MediaFile;
use FileMagician\Modules\MediaLibrary\Services\MediaLibrary;
use RuntimeException;

final class MediaController
{
    public static function dispatch(): never
    {
        session_write_close();
        header('Cache-Control: private, no-store');
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            respond(static function () {
                if (($_POST['refresh'] ?? '') !== '1' || isset($_GET['file'])) {
                    throw new RuntimeException('Invalid media refresh request.', 400);
                }
                return MediaLibrary::catalog(true);
            });
        }
        if (!isset($_GET['file'])) respond(MediaLibrary::catalog(...));
        $relative = $_GET['file'];
        $source = $_GET['source'] ?? '';
        try {
            [$file, $info] = MediaLibrary::open($source, $relative);
        } catch (RuntimeException) {
            httpResCode(404);
            exit;
        }
        MediaFile::send($file, $info, isset($_GET['thumbnail']));
    }
}
