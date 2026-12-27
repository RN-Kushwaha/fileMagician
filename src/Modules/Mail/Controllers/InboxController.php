<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Controllers;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Modules\Forms\Repositories\FormEntries;
use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Forms\Services\InboxBackup;
use FileMagician\Modules\Mail\DTOs\FormSite;
use RuntimeException;

/** Dispatch only the supported inbox views after the router checks access and CSRF. */
final class InboxController
{
    public static function dispatch(): never
    {
        session_write_close();
        header('Cache-Control: no-store');
        respond(static function (): array {
            $view = $_GET['view'] ?? '';
            $handle = match ($view) {
                '' => self::handle(...),
                'mailboxes' => MailboxController::handle(...),
                'threads' => ThreadController::handle(...),
                'campaigns' => CampaignController::handle(...),
                'audience' => AudienceController::handle(...),
                'templates' => TemplateController::handle(...),
                'mail' => MailController::handle(...),
                default => throw new RuntimeException('Unknown inbox view.', 400),
            };
            $folder = $_GET['folder'] ?? '';
            if (!is_string($folder)) throw new RuntimeException('Choose a site folder.', 400);
            if (Projects::mode() === 'local') define('FM_MAIL_FORCE_CAPTURE', true);
            return $handle(new FormSite(workspace()->path($folder), $view === ''));
        });
    }

    private static function handle(FormSite $form): array
    {
        $dir = $form->directory;
        if (($_GET['list'] ?? '') === 'backup' && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $download = static fn() => InboxBackup::download(new FormEntries($dir));
            if (is_dir($dir)) FormStorage::locked($dir, 'limits', $download);
            else $download();
            exit;
        }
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
                    if ($action === 'delete') {
                        $path = $dir . '/mail-thread-' . FormEntries::reference($_POST['id']) . '.state';
                        if (is_file($path) && !unlink($path)) throw new RuntimeException('Could not remove conversation metadata.', 503);
                    }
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
    }
}
