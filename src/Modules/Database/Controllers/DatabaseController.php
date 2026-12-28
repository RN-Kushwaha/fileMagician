<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Controllers;

final class DatabaseController
{
    public static function dispatch(): void
    {
        session_write_close();
        $page = 'database';
        $pageTitle = $statusLabel = 'Database';
        $refreshUrl = routeUrl($page);
        require __DIR__ . '/../Views/index.php';
    }
}
