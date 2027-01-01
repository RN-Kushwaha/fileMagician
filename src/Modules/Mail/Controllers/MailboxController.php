<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Controllers;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Modules\Mail\DTOs\FormSite;
use FileMagician\Modules\Mail\Providers\ImapMailbox;
use RuntimeException;

/** Handle the mailbox view of the authenticated form inbox. */
final class MailboxController
{
    public static function handle(FormSite $form): array
    {
        $dir = $form->directory;
        $mailboxes = new ImapMailbox($dir);
        $writable = Projects::mode() !== 'readonly';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $action = $_POST['action'] ?? '';
            if (!$writable) throw new RuntimeException('Opening an IMAP message can change its read state.', 403);
            if (in_array($action,['refresh','open','folders','create','rename','read','unread','trash'],true)) {
                $id = $_POST['mailbox'] ?? '';
                $folder = $_POST['mailFolder'] ?? 'INBOX';
                $uid = $_POST['uid'] ?? '';
                $revision = $_POST['revision'] ?? '';
                $validity = $_POST['validity'] ?? '';
                $name = $_POST['newFolder'] ?? '';
                foreach ([$id,$folder,$uid,$revision,$validity,$name] as $value) {
                    if (!is_string($value)) throw new RuntimeException('Choose a mailbox and folder.',400);
                }
                if ($action === 'refresh') return $mailboxes->refresh($id,$folder,$revision);
                if ($action === 'create' || $action === 'rename') {
                    if ($action === 'rename' && $folder === '') throw new RuntimeException('Choose a folder to rename.',400);
                    $mailboxes->editFolder($id,$revision,$name,$action === 'rename' ? $folder : '');
                    return ['folder'=>$name];
                }
                if ($action === 'folders') return ['folders'=>$mailboxes->folders($id)];
                if ($action === 'trash') {
                    if (($_POST['confirm'] ?? '') !== '1') throw new RuntimeException('Confirm the move to Trash.',400);
                    $mailboxes->trash($id,$folder,$uid,$revision,$validity);
                    return ['notice'=>'Message moved to Trash.'];
                }
                return ['message'=>$mailboxes->message($id,$folder,$uid,$revision,$validity,$action === 'open' ? null : $action === 'read')];
            }
            if ($action === 'save') {
                $mailboxes->save($_POST);
            } elseif ($action === 'remove' && is_string($_POST['reference'] ?? null)) {
                $mailboxes->remove($_POST['reference']);
            } else {
                throw new RuntimeException('Choose a mailbox action.', 400);
            }
        }
        return ['accounts'=>$writable ? $mailboxes->list() : [],'writable'=>$writable];
    }
}
