<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

use FileMagician\Pages\FormEntries;
use FileMagician\Pages\FormStorage;
use FileMagician\Pages\InboxBackup;
use FileMagician\Storage\Projects;
use FileMagician\Storage\Config;

session_write_close();
header('Cache-Control: no-store');

function deployedFormDirectory(string $site): string
{
    return FormStorage::directory($site, Config::get('FILEMAGICIAN_FORM_ROOT') ?: null);
}

function deployedFormSite(bool $requireDeployment = true): string
{
    $folder = $_GET['folder'] ?? '';
    if (!is_string($folder)) throw new RuntimeException('Choose a site folder.', 400);
    $site = workspace()->path($folder);
    if (!is_dir($site)) throw new RuntimeException('Choose a folder.', 400);
    if ($requireDeployment && !is_dir(deployedFormDirectory($site)) && !is_file($site . '/forms.php')) {
        throw new RuntimeException('No forms.php here. Choose the folder where you uploaded your exported site.', 404);
    }
    return $site;
}

if (($_GET['view'] ?? '') === 'mail') {
    require __DIR__ . '/../Mail/handle.php';
}
if (($_GET['list'] ?? '') === 'backup' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $dir = deployedFormDirectory(deployedFormSite());
        if (is_dir($dir)) {
            FormStorage::locked($dir, 'limits', static fn() => InboxBackup::download(new FormEntries($dir)));
        } else {
            InboxBackup::download(new FormEntries($dir));
        }
        exit;
    } catch (RuntimeException $error) {
        respond(static function () use ($error) { throw $error; });
    }
}
respond(static function () {
    $dir = deployedFormDirectory(deployedFormSite());
    $writable = Projects::mode() !== 'readonly';
    $operation = static function () use ($dir, $writable) {
        $entries = new FormEntries($dir);
        $notice = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $action = $_POST['action'] ?? '';
            if ($action === 'enableSqlite') {
                $entries->enableSqlite();
                $notice = 'SQLite storage is active.';
            } elseif ($action === 'restore') {
                $result = InboxBackup::restore($entries, $_FILES['backup'] ?? []);
                $notice = 'Restored ' . $result['added'] . ' submissions. Kept ' . $result['skipped'] . ' matching entries.';
            } else {
                if (!is_string($_POST['id'] ?? null) || !is_string($action)) {
                    throw new RuntimeException('Invalid submission or action.', 400);
                }
                $entries->change($_POST['id'], $action);
            }
        }
        $ids = $entries->ids(($_GET['filter'] ?? '') === 'unread' && ($_GET['list'] ?? '') !== 'signups');
        if (($_GET['list'] ?? '') === 'signups') {
            $emails = [];
            foreach ($ids as $id) {
                $entry = $entries->read($id);
                if (($entry['kind'] ?? '') !== 'newsletter' || empty($entry['signupField'])) continue;
                foreach ($entry['answers'] as $answer) {
                    if ($answer['name'] === $entry['signupField'] && filter_var($answer['value'], FILTER_VALIDATE_EMAIL)) {
                        $emails[strtolower($answer['value'])] = $answer['value'];
                    }
                }
            }
            return ['emails'=>array_values($emails)];
        }
        $size = 20;
        $pages = max(1, (int)ceil(count($ids) / $size));
        $page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
        $items = [];
        foreach (array_slice($ids, ($page - 1) * $size, $size) as $id) {
            $entry = $entries->read($id);
            if (!$entry) continue;
            $items[] = ['id'=>$id, 'read'=>str_ends_with($id, '-read')] + $entry;
        }
        $canEnableSqlite = $writable && $entries->backend() === 'files' && FormEntries::sqliteAvailable() && $entries->ids() === [];
        return ['items'=>$items,'page'=>$page,'pages'=>$pages,'total'=>count($ids),'writable'=>$writable,
            'storage'=>$entries->backend(),'canEnableSqlite'=>$canEnableSqlite,'notice'=>$notice];
    };
    return is_dir($dir) || $_SERVER['REQUEST_METHOD'] === 'POST'
        ? FormStorage::locked($dir, 'limits', $operation) : $operation();
});
