<?php
declare(strict_types=1);

namespace FileMagician\Modules\Files\Controllers;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Core\Storage\State;
use FileMagician\Core\Storage\StageLocation;
use FileMagician\Modules\Terminal\Providers\TerminalProvider;
use RuntimeException;

final class ManagerController
{
    public static function dispatch(): void
    {
        session_write_close();
        if (($_GET['panel'] ?? '') === 'database') {
            header('Location: ' . routeUrl('database'));
            exit;
        }
        $projectTerminal = Projects::id() !== null || StageLocation::id() !== null;
        $localTerminalPort = !$projectTerminal && defined('FM_LOCAL_TERMINAL_PORT') && !defined('FM_PACKAGED') ? FM_LOCAL_TERMINAL_PORT : null;
        $provider = $projectTerminal || $localTerminalPort ? null : TerminalProvider::configured();
        fileMagicianPolicy($provider['origin'] ?? '', $localTerminalPort, httpsMedia:true);

        try {
            $workspaceRoot = realpath(State::workspace());
        } catch (RuntimeException) {
            $workspaceRoot = false;
        }
        $projectName = StageLocation::id() ? 'Staging · ' . StageLocation::name() : Projects::name();
        $projectSlug = Projects::slug();
        $projectsUrl = routeUrl('projects', $projectSlug === null ? [] : ['from'=>$projectSlug]);
        try {
            $approvedProjects = Projects::all();
        } catch (RuntimeException) {
            $approvedProjects = [];
        }
        $projectMode = Projects::mode();
        $saveMode = match ($projectMode) { 'live'=>'review', 'readonly'=>'readonly', default=>'immediate' };
        $draftScope = hash('sha256', FM_PUBLIC . "\0" . ($workspaceRoot ?: '') . "\0" . loginCredentials()['email']);
        require __DIR__ . '/../Views/index.php';
    }
}
