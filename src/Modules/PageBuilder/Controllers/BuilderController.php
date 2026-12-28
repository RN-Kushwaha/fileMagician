<?php
declare(strict_types=1);

namespace FileMagician\Modules\PageBuilder\Controllers;

use FileMagician\Core\Configuration\Projects;

final class BuilderController
{
    public static function dispatch(): void
    {
        session_write_close();
        $builderProject = Projects::name();
        $builderScope = $builderProject === null || ($_GET['scope'] ?? null) === 'account' ? 'account' : 'project';
        $builderContext = $builderScope === 'account' ? 'Account sandbox' : $builderProject;
        $draftProject = $builderScope === 'project' ? Projects::id() : 'account';
        $siteParam = $_GET['site'] ?? null;
        $builderSite = is_string($siteParam) && preg_match('/^[a-f0-9]{32}$/D', $siteParam) ? $siteParam : '';
        $builderDraftKey = hash('sha256', FM_PUBLIC . "\0" . $draftProject . "\0" . strtolower(loginCredentials()['email']) . ($builderSite === '' ? '' : "\0" . $builderSite));
        fileMagicianPolicy(httpsImages:true, httpsMedia:true, mapPreview:true, socialPreview:true);
        $escape = static fn(string $text): string => h($text, ENT_QUOTES | ENT_SUBSTITUTE);
        require __DIR__ . '/../Views/index.php';
    }
}
