<?php
declare(strict_types=1);

namespace FileMagician\Modules\Settings\Controllers;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Core\Storage\Database;
use FileMagician\Modules\Auth\Controllers\BackupCodeController;

final class SettingsController
{
    public static function dispatch(): void
    {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (($_GET['section'] ?? null) === 'backup') {
                BackupCodeController::dispatch();
                return;
            }
            WorkspaceController::dispatch();
        }
        if (!defined('FM_PUBLIC') || ($_SERVER['HTTP_X_FILEMAGICIAN_VIEW'] ?? '') !== 'workspace') {
            http_response_code(404);
            exit;
        }
        header('X-FileMagician-View: workspace');
        $sections = settingsSections();
        $section = $_GET['section'] ?? 'editor';
        if (!is_string($section) || !isset($sections[$section])) $section = 'editor';
        $hasWorkspace = Projects::id() !== null || !Projects::managed();
        $database = $section === 'editor' && $hasWorkspace ? Database::open() : null;
        require __DIR__ . '/../Views/content.php';
    }
}
