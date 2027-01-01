<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Controllers;

use FileMagician\Core\Configuration\Projects;

final class WorkspaceController
{
    public const VIEWS = [
        'conversations'=>['mailThreads', 'Conversations', 'Inbox'],
        'mailboxes'=>['mailboxesPanel', 'Connected mailboxes'],
        'templates'=>['emailDesigner', 'Email templates', 'Templates & newsletters'],
        'subscribers'=>['mailAudience', 'Subscribers'],
        'campaigns'=>['mailCampaigns', 'Campaigns'],
        'connections'=>['mailConnectionPanel', 'Connections', 'Delivery'],
        'test'=>['mailTestPanel', 'Transport test'],
        'history'=>['mailHistory', 'Delivery history'],
        'catcher'=>['mailCatcher', 'Mail Catcher'],
        'settings'=>['mailDefaultsPanel', 'Mail settings', 'Configuration'],
    ];

    public static function dispatch(): void
    {
        session_write_close();
        if (Projects::mode() === 'local') define('FM_MAIL_FORCE_CAPTURE', true);
        fileMagicianPolicy();
        $folder = is_string($_GET['folder'] ?? null) ? $_GET['folder'] : '';
        $submission = is_string($_GET['submission'] ?? null) ? $_GET['submission'] : '';
        $view = $_GET['view'] ?? '';
        if ($view === '') $view = $submission !== '' ? 'history' : 'conversations';
        if ($view === 'defaults') $view = 'settings';
        $views = self::VIEWS;
        if (!is_string($view) || !isset($views[$view])) {
            httpResCode(404);
            exit;
        }
        $siteParams = $folder === '' ? [] : ['folder'=>$folder];
        $historyParams = $submission === '' ? [] : ['submission'=>$submission];
        $mailTitle = $views[$view][1];
        $refreshUrl = routeUrl('mail', ['view'=>$view] + $siteParams + ($view === 'history' ? $historyParams : []));
        require __DIR__ . '/../Views/index.php';
    }
}
