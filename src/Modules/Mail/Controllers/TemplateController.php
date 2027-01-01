<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Controllers;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Modules\Forms\Repositories\FormEntries;
use FileMagician\Modules\Mail\DTOs\FormSite;
use FileMagician\Modules\Mail\Providers\TemplateLink;
use FileMagician\Modules\Mail\Providers\Transport;
use FileMagician\Modules\Mail\Repositories\Connections;
use FileMagician\Modules\Mail\Repositories\TemplateStore;
use FileMagician\Modules\Mail\Services\DeliveryQueue;
use FileMagician\Modules\Mail\Services\EmailTemplate;
use FileMagician\Modules\Mail\Services\TemplateStarters;
use RuntimeException;

/** Handle the template view of the authenticated form inbox. */
final class TemplateController
{
    private static function example(): array
    {
        return [
            'form'=>'Contact form','received'=>gmdate('c'),
            'answers'=>[
                ['name'=>'name','label'=>'Name','value'=>'Alex Morgan'],
                ['name'=>'email','label'=>'Email','value'=>'alex@example.invalid'],
                ['name'=>'message','label'=>'Message','value'=>'May I learn more about your services?'],
            ],
        ];
    }

    public static function handle(FormSite $form): array
    {
        $dir = $form->directory;
        $store = new TemplateStore($dir);
        $entry = static function (string $id) use ($dir): ?array {
            return (new FormEntries($dir))->read($id);
        };
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            if (($_GET['senders'] ?? '') === '1') {
                $connections = [];
                foreach (Connections::load($dir)['connections'] as $reference=>$connection) {
                    $connections[] = ['reference'=>$reference,'name'=>$connection['name'],'mode'=>Connections::mode($connection)];
                }
                return ['connections'=>$connections];
            }
            $id = $_GET['template'] ?? '';
            if (!is_string($id)) throw new RuntimeException('Choose a template.', 400);
            if ($id !== '') return $store->get($id);
            $samples = [];
            if (($_GET['samples'] ?? '') === '1') {
                $entries = new FormEntries($dir);
                foreach ($entries->records(limit:20) as ['id'=>$id, 'entry'=>$record]) {
                    $samples[] = ['id'=>$id, 'form'=>$record['form'], 'received'=>$record['received']];
                }
            }
            $gallery = ($_GET['gallery'] ?? '') === '1';
            $starters = ($_GET['starters'] ?? '') === '1';
            if ($gallery || $starters) {
                $fields = EmailTemplate::fields(self::example(), 'SAMPLE-001', [
                    'name'=>'Example site', 'verification_url'=>'https://example.invalid/verify',
                    'unsubscribe_url'=>'https://example.invalid/unsubscribe',
                ]) + TemplateStarters::examples();
            }
            $templates = $store->list($gallery ? static fn(array $item) => EmailTemplate::render($item, $fields)['html'] : null);
            $response = ['templates'=>$templates, 'samples'=>$samples, 'writable'=>Projects::mode() !== 'readonly'];
            if ($starters) $response['starters'] = TemplateStarters::gallery($fields);
            return $response;
        }
        $encoded = $_POST['template'] ?? '';
        if (!is_string($encoded) || strlen($encoded) > 96000) throw new RuntimeException('This template is too large.', 413);
        $template = json_decode($encoded, true, 16);
        $action = $_POST['action'] ?? '';
        if ($action === 'delete') {
            if (Projects::mode() === 'readonly') throw new RuntimeException('This project is read-only.', 403);
            $id = $_POST['id'] ?? '';
            $version = filter_var($_POST['version'] ?? '', FILTER_VALIDATE_INT);
            if (!is_string($id) || !$version || $version < 1) throw new RuntimeException('Choose a saved template and version.', 400);
            $store->delete($id, $version);
            return ['deleted'=>$id];
        }
        if ($action === 'save' || $action === 'restore') {
            $id = $_POST['id'] ?? '';
            $version = filter_var($_POST['version'] ?? '', FILTER_VALIDATE_INT);
            $restore = $action === 'restore' ? filter_var($_POST['restore'] ?? '', FILTER_VALIDATE_INT) : null;
            if (!is_string($id) || $version === false || $restore === false || ($restore === null && !is_array($template))) {
                throw new RuntimeException('Choose a valid template and version.', 400);
            }
            return $store->save($id, $version, $template ?? [], $restore);
        }
        if ($action === 'checkLink' && is_array($template)) {
            $index = filter_var($_POST['index'] ?? '', FILTER_VALIDATE_INT);
            if ($index === false || ($_POST['confirm'] ?? '') !== '1' || Projects::mode() === 'readonly') {
                throw new RuntimeException('Confirm an individual link check.',403);
            }
            return ['notice'=>TemplateLink::check(EmailTemplate::normalize($template)['blocks'][$index] ?? [])];
        }
        if (in_array($action, ['canvas','source','document'], true) && is_array($template)) {
            return ['html'=>EmailTemplate::authoring($template, $action)];
        }
        if ($action === 'editableText' && is_array($template)) {
            $text = EmailTemplate::editableText($template);
            if (strlen($text) > 12000) throw new RuntimeException('Shorten the content before creating a text override.',413);
            return ['text'=>$text];
        }
        if (!in_array($action, ['preview','eml','test'], true) || !is_array($template)) {
            throw new RuntimeException('Choose a valid template action.', 400);
        }
        $sample = $_POST['sample'] ?? '';
        if (!is_string($sample) || ($sample !== '' && !preg_match('/^\d{10}-[a-f0-9]{24}(?:-read)?$/D', $sample))) {
            throw new RuntimeException('Choose a valid sample submission.', 400);
        }
        $record = $sample === '' ? self::example() : ($entry($sample) ?? throw new RuntimeException('The sample submission changed. Reopen the site to refresh the list.', 409));
        $fields = EmailTemplate::fields($record, $sample === '' ? 'SAMPLE-001' : FormEntries::reference($sample), [
            'name'=>is_string($_POST['siteName'] ?? null) ? substr($_POST['siteName'], 0, 120) : 'Example site',
            'logo'=>is_string($_POST['siteLogo'] ?? null) && strlen($_POST['siteLogo']) <= 1000 ? $_POST['siteLogo'] : '',
            'verification_url'=>'https://example.invalid/verify',
            'unsubscribe_url'=>'https://example.invalid/unsubscribe',
        ]);
        if ($sample === '') $fields['reset_url'] = 'https://example.invalid/reset';
        if ($sample === '' && $action === 'preview') $fields += TemplateStarters::examples();
        $message = EmailTemplate::render($template, $fields);
        if ($action === 'preview') return $message + ['fields'=>array_keys($fields)];
        if ($message['subject'] === '' || in_array('Add message content.', $message['warnings'], true)) {
            throw new RuntimeException('Add a subject and message before exporting or sending.', 400);
        }
        $to = $_POST['to'] ?? '';
        if (!is_string($to)) throw new RuntimeException('Choose a recipient.', 400);
        if ($action === 'eml') {
            if ($to !== '' && !Connections::address($to)) throw new RuntimeException('Enter a valid recipient.', 400);
            return ['eml'=>Transport::templateEml($message, $to ?: 'preview@example.invalid')];
        }
        $reference = $_POST['reference'] ?? '';
        if ($reference !== '' && !Connections::reference($reference)) throw new RuntimeException('Choose a connection.', 400);
        $queue = new DeliveryQueue($dir);
        $id = $queue->enqueue($to, $message['subject'], $message['text'], $message['html'], $reference,
            ($_POST['confirmLive'] ?? '') === '1');
        return ['id'=>$id, 'notice'=>$queue->run('immediate', $id)['detail']];
    }
}
