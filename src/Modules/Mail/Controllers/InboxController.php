<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Controllers;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Core\Storage\State;
use FileMagician\Modules\Files\Services\Workspace;
use FileMagician\Modules\Forms\Repositories\FormEntries;
use FileMagician\Modules\Forms\Repositories\SiteDatabase;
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
                'mail' => null,
                default => throw new RuntimeException('Unknown inbox view.', 400),
            };
            $folder = $_GET['folder'] ?? '';
            if (!is_string($folder)) throw new RuntimeException('Choose a site folder.', 400);
            if (Projects::mode() === 'local') define('FM_MAIL_FORCE_CAPTURE', true);
            // Preserve inbox request ordering without blocking workspace edits during SMTP or IMAP.
            $inboxLock = State::lock('inbox.lock', $_SERVER['REQUEST_METHOD'] === 'POST');
            $workspace = Workspace::configured(readOnly: true);
            $root = $workspace->path('/');
            $form = new FormSite($workspace->path($folder), $view === '');
            unset($workspace);
            return $handle === null ? MailController::handle($form, $root) : $handle($form);
        });
    }

    private static function handle(FormSite $form): array
    {
        $dir = $form->directory;
        if (($_GET['list'] ?? '') === 'backup' && $_SERVER['REQUEST_METHOD'] === 'GET') {
            InboxBackup::download(new FormEntries($dir));
            exit;
        }
        $writable = Projects::mode() !== 'readonly';
        $operation = static function () use ($dir, $writable) {
            $entries = new FormEntries($dir);
            $notice = '';
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $action = $_POST['action'] ?? '';
                if ($action === 'restore') {
                    $result = InboxBackup::restore($entries, $_FILES['backup'] ?? []);
                    $notice = 'Restored ' . $result['added'] . ' submissions. Kept ' . $result['skipped'] . ' matching entries.';
                } else {
                    if (!is_string($_POST['id'] ?? null) || !is_string($action)) {
                        throw new RuntimeException('Invalid submission or action.', 400);
                    }
                    $entries->change($_POST['id'], $action);
                }
            }
            if (($_GET['list'] ?? '') === 'signups') {
                $emails = [];
                foreach ($entries->records() as ['entry'=>$entry]) {
                    if (($entry['kind'] ?? '') !== 'newsletter' || empty($entry['signupField'])) continue;
                    foreach ($entry['answers'] as $answer) {
                        if ($answer['name'] === $entry['signupField'] && filter_var($answer['value'], FILTER_VALIDATE_EMAIL)) {
                            $emails[strtolower($answer['value'])] = $answer['value'];
                        }
                    }
                }
                return ['emails'=>array_values($emails)];
            }
            $unread = ($_GET['filter'] ?? '') === 'unread';
            $total = $entries->total($unread);
            $size = 20;
            $pages = max(1, (int)ceil($total / $size));
            $page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
            $items = [];
            foreach ($entries->records($unread, $size, ($page - 1) * $size) as ['id'=>$id, 'entry'=>$entry]) {
                $items[] = ['id'=>$id, 'read'=>str_ends_with($id, '-read')] + $entry;
            }
            return ['items'=>$items,'page'=>$page,'pages'=>$pages,'total'=>$total,'writable'=>$writable,
                'storage'=>'sqlite','canEnableSqlite'=>false,'notice'=>$notice];
        };
        return SiteDatabase::open($dir)->transaction($operation, write:$_SERVER['REQUEST_METHOD'] === 'POST');
    }
}
