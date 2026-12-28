<?php
declare(strict_types=1);

namespace FileMagician\Modules\Images\Controllers;

final class ImageController
{
    public static function dispatch(): void
    {
        session_write_close();
        if (!isset($_GET['image']) && ($_GET['route'] ?? null) !== 'imageNew') {
            header('Location: ' . (pageReturnUrl($_GET) ?? routeUrl('imageNew')));
            exit;
        }
        require __DIR__ . '/../Views/index.php';
    }
}
