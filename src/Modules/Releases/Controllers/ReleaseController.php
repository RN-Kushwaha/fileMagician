<?php
declare(strict_types=1);

namespace FileMagician\Modules\Releases\Controllers;

use FileMagician\Core\Configuration\Projects;

final class ReleaseController
{
    public static function dispatch(): void
    {
        if (Projects::mode() === 'readonly') {
            httpResCode(403);
            exit('Releases require a writable workspace.');
        }
        $project = Projects::name() ?? 'Default workspace';
        $projectPageParams = Projects::slug() === null ? [] : ['from'=>Projects::slug()];
        $canEdit = !Projects::managed();
        header('Cache-Control: no-store');
        require __DIR__ . '/../Views/index.php';
    }
}
