<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use FileMagician\Core\Configuration\Projects;
use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Mail\DTOs\FormSite;
use FileMagician\Modules\Mail\Repositories\Connections;
use FileMagician\Modules\Mail\Repositories\TemplateStore;
use FileMagician\Modules\Mail\Services\DeliveryQueue;
use FileMagician\Modules\Mail\Services\EmailTemplate;
use FileMagician\Modules\Mail\Services\Threads;
use RuntimeException;

/** Handle the thread view of the authenticated form inbox. */
final class ThreadController
{
    public static function handle(FormSite $form): array
    {
        $dir = $form->directory;
        $threads = new Threads($dir);
        $id = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['id'] ?? '') : ($_GET['id'] ?? '');
        if (!is_string($id)) throw new RuntimeException('Choose a conversation.', 400);
        $writable = Projects::mode() !== 'readonly';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!$writable) throw new RuntimeException('This workspace is read-only.',403);
            if (($_POST['action'] ?? '') === 'template') {
                $template = $_POST['template'] ?? null;
                if (!is_string($template)) throw new RuntimeException('Choose a saved reply.',400);
                $design = (new TemplateStore($dir))->get($template)['template'];
                $thread = FormStorage::locked($dir, 'limits', static fn() => $threads->find($id));
                $entry = $thread['record'];
                $fields = EmailTemplate::fields($entry,$id === 'compose' ? '' : $id,$entry['site'] ?? []);
                $message = EmailTemplate::render($design,$fields);
                if (strlen($message['text']) > 32000) throw new RuntimeException('This saved reply is too long.',400);
                return ['text'=>$message['text'],'subject'=>$message['subject'],'warnings'=>$message['warnings']];
            }
            if (($_POST['action'] ?? '') === 'move') {
                $ids = $_POST['ids'] ?? '';
                $destination = $_POST['destination'] ?? '';
                if (!is_string($ids) || strlen($ids) > 1000 || !is_string($destination)) throw new RuntimeException('Choose conversations and a destination.',400);
                $threads->move(explode(',', $ids), $destination);
                return ['notice'=>'Conversations moved.'];
            }
            if (($_POST['action'] ?? '') === 'save') {
                return ['metadata'=>$threads->save($id, $_POST)];
            }
            if (($_POST['action'] ?? '') !== 'send') throw new RuntimeException('Choose a conversation action.', 400);
            $thread = FormStorage::locked($dir, 'limits', static fn() => $threads->find($id));
            $reference = $_POST['reference'] ?? '';
            $to = $_POST['to'] ?? '';
            $subject = $_POST['subject'] ?? '';
            $body = $_POST['text'] ?? '';
            if (!is_string($to) || !is_string($subject) || !is_string($body) || ($reference !== '' && !Connections::reference($reference))) {
                throw new RuntimeException('Check the recipient, body and connection.', 400);
            }
            $scheduled = $_POST['scheduled'] ?? '';
            if (!is_string($scheduled)) throw new RuntimeException('Choose a valid send time.', 400);
            $at = 0;
            if ($scheduled !== '') {
                $date = DateTimeImmutable::createFromFormat('Y-m-d\\TH:i:s.v\\Z', $scheduled, new DateTimeZone('UTC'));
                if (!$date || $date->format('Y-m-d\\TH:i:s.v\\Z') !== $scheduled || $date->getTimestamp() <= time()
                    || $date->getTimestamp() > time() + 31536000) {
                    throw new RuntimeException('Choose a send time within the next year.', 400);
                }
                $at = $date->getTimestamp();
            }
            $attachment = isset($_POST['attachmentName']) ? ['name'=>$_POST['attachmentName'],'bytes'=>$_POST['attachmentBytes'] ?? null] : [];
            $signature = $_POST['signature'] ?? '';
            if (!is_string($signature) || strlen($signature) > 2000) throw new RuntimeException('Check the signature length.', 400);
            if ($signature !== '') $body .= "\n\n" . $signature;
            $html = '';
            if (($_POST['format'] ?? '') === 'html') {
                if (strlen($body) > 4800) throw new RuntimeException('HTML replies can contain up to 4800 bytes including the signature.',400);
                $rendered = EmailTemplate::render(['subject'=>$subject,'blocks'=>[['type'=>'html','text'=>$body]]],[]);
                $html = $rendered['html'];
                $body = $rendered['text'];
                if (trim($body) === '') throw new RuntimeException('Add text to the reply.',400);
            }
            $queue = new DeliveryQueue($dir);
            $job = $queue->enqueue($to, $subject, $body, $html, $reference, ($_POST['confirmLive'] ?? '') === '1',
                submission:$id === 'compose' ? '' : $thread['id'], action:($id === 'compose' ? 'compose-' : 'reply-') . bin2hex(random_bytes(12)),
                attachment:$attachment, notBefore:$at);
            $queued = $queue->get($job);
            $result = $at && $queued['state'] === 'queued' ? 'Scheduled for ' . gmdate('Y-m-d H:i', $at) . ' UTC.' : $queue->run('immediate', $job)['detail'];
            return ['notice'=>$result, 'job'=>$job];
        }
        $work = static function () use ($threads, $id, $writable) {
            if ($id !== '') return $threads->find($id) + ['writable'=>$writable];
            $folder = $_GET['mailFolder'] ?? 'inbox';
            $query = $_GET['q'] ?? '';
            $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>200]]) ?: 1;
            if (!is_string($folder) || !is_string($query)) throw new RuntimeException('Choose a folder or search term.', 400);
            return $threads->list($folder, substr($query, 0, 240), 25 * ($page - 1)) + ['page'=>$page, 'writable'=>$writable];
        };
        return is_dir($dir) ? FormStorage::locked($dir, 'limits', $work) : $work();
    }
}
