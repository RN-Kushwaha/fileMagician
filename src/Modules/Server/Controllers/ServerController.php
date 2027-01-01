<?php
declare(strict_types=1);

namespace FileMagician\Modules\Server\Controllers;

use FileMagician\Core\Storage\Database;
use FileMagician\Modules\Activity\Services\Activity;
use FileMagician\Modules\Server\Services\ServerReport;

final class ServerController
{
    public static function dispatch(): void
    {
        session_write_close();
        $indexed = Database::open() !== null;
        $shortcutScope = browserShortcutScope();
        $views = Activity::sections($indexed);
        $view = $_SERVER['REQUEST_METHOD'] === 'POST' ? 'server' : ($_GET['view'] ?? 'server');
        if (!is_string($view) || !isset($views[$view])) $view = 'server';
        $query = $_GET['q'] ?? '';
        if (!is_string($query) || strlen($query) > 200) {
            httpResCode(400);
            exit('Invalid search.');
        }
        $escape = static fn($value) => h((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $page = 'server';
        $pageTitle = $views[$view] ?? 'Server information';
        $refreshUrl = routeUrl($page, $view === 'server' ? ($query === '' ? [] : ['q'=>$query]) : ['view'=>$view]);
        if ($view === 'server') {
            $report = ServerReport::data($query);
        }
        require __DIR__ . '/../Views/index.php';
    }
}
