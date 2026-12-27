<?php
declare(strict_types=1);

namespace FileMagician\Modules\Settings\Controllers;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Core\Storage\State;
use RuntimeException;

final class WorkspaceController
{
    public static function dispatch(): never
    {
        respond(static function () {
            if (Projects::managed() || Projects::id() !== null) {
                throw new RuntimeException('Open Projects to choose a workspace.', 403);
            }
            if (isset($_POST['browseWorkspace'])) return State::workspaceFolders($_POST['workspaceFolder'] ?? '');
            $path = State::chooseWorkspace($_POST['workspaceMode'] ?? null, $_POST['workspaceFolder'] ?? null);
            State::saveWorkspace($path);
            return ['location'=>routeUrl('manager')];
        });
    }
}
