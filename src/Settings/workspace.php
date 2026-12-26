<?php
declare(strict_types=1);

/** Persist the authenticated workspace choice after the dispatcher checks CSRF. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

use FileMagician\Storage\State;

respond(static function () {
    if (FileMagician\Storage\Projects::managed() || FileMagician\Storage\Projects::id() !== null) {
        throw new RuntimeException('Open Projects to choose a workspace.', 403);
    }
    if (isset($_POST['browseWorkspace'])) return State::workspaceFolders($_POST['workspaceFolder'] ?? '');
    $path = State::chooseWorkspace($_POST['workspaceMode'] ?? null, $_POST['workspaceFolder'] ?? null);
    State::saveWorkspace($path);
    return ['location'=>routeUrl('manager')];
});
