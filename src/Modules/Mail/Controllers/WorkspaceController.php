<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Controllers;

use FileMagician\Core\Configuration\Projects;

final class WorkspaceController
{
    public static function dispatch(): void
    {
        session_write_close();
        if (Projects::mode() === 'local') define('FM_MAIL_FORCE_CAPTURE', true);
        fileMagicianPolicy();
        $folder = is_string($_GET['folder'] ?? null) ? $_GET['folder'] : '';
        require __DIR__ . '/../Views/index.php';
    }
}
