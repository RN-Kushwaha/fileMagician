<?php
declare(strict_types=1);

namespace FileMagician\Modules\Server\Controllers;

use FileMagician\Modules\Server\Services\UpdateCheck;
use FileMagician\Modules\Server\Services\UpdateInstaller;
use RuntimeException;

final class UpdateController
{
    public static function dispatch(): void
    {
        $action = $_POST['action'] ?? 'check';
        $recent = ($_SESSION['started'] ?? 0) >= time() - 300;
        session_write_close();
        if ($action !== 'check') {
            respond(static function () use ($action, $recent) {
                if ($action !== 'install') throw new RuntimeException('Unknown update action.', 400);
                if (!$recent) throw new RuntimeException('Sign in again before installing updates.', 428);
                ignore_user_abort(true);
                return UpdateInstaller::install($_POST['tag'] ?? null);
            });
        }
        respond(static fn() => UpdateCheck::check());
    }
}
