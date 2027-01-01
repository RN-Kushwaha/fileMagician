<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Controllers;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Modules\Mail\DTOs\FormSite;
use FileMagician\Modules\Mail\Providers\Transport;
use FileMagician\Modules\Mail\Repositories\Connections;
use FileMagician\Modules\Mail\Services\DeliveryQueue;
use FileMagician\Modules\Mail\Services\Threads;
use RuntimeException;

/** Handle the mail view of the authenticated form inbox. */
final class MailController
{
    public static function handle(FormSite $form, string $root): array
    {
        $site = $form->path;
        $dir = $form->directory;
        $queue = new DeliveryQueue($dir);
        $settings = Connections::load($dir);
        $parent = '';
        if ($root !== $site) {
            try {
                $parent = FormSite::storage($root);
            } catch (RuntimeException) {
                // A workspace may contain several document roots.
            }
        }
        $notice = '';
        if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['message'])) {
            if (!is_string($_GET['message'])) throw new RuntimeException('Choose a captured message.', 400);
            $job = $queue->get($_GET['message'], true);
            if ($job['state'] !== 'captured') throw new RuntimeException('Choose a captured message.', 404);
            unset($job['bcc']);
            return ['message'=>$job];
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $required = static function (string $key, string $default = ''): string {
                $value = $_POST[$key] ?? $default;
                if (!is_string($value)) throw new RuntimeException('Invalid value for ' . $key . '.', 400);
                return $value;
            };
            $action = $required('action');
            $reference = $required('reference');
            if ($reference !== '' && !Connections::reference($reference)) {
                throw new RuntimeException('Invalid connection reference.', 400);
            }
            if (in_array($action, ['saveConnection','removeConnection','saveDefaults'], true)) {
                Connections::update($dir, $_POST, $parent);
                $settings = Connections::load($dir);
                $notice = 'Private mail settings saved.';
            } elseif ($action === 'diagnose') {
                $connection = $settings['connections'][$reference] ?? null;
                if (!$connection) throw new RuntimeException('Choose a saved connection.', 400);
                $notice = Transport::check($connection);
            } elseif ($action === 'test' || $action === 'replay') {
                $live = $required('confirmLive') === '1';
                $id = $action === 'replay'
                    ? $queue->replay($required('id'),$required('to'),$reference,$live)
                    : $queue->enqueue($required('to'),$required('subject','fileMagician delivery test'),
                        $required('text','This is a fileMagician transport test.'),$required('html'),$reference,$live,$required('simulation'),
                        attachment:isset($_POST['attachmentName'])
                            ? ['name'=>$required('attachmentName'),'bytes'=>$required('attachmentBytes')] : []);
                $notice = $queue->run('immediate', $id)['detail'];
            } elseif ($action === 'process') {
                $notice = $queue->run('manual', $queue->materializeIntake())['detail'] ?? 'No due jobs.';
                $removed = (new Threads($dir))->purgeTrash();
                if ($removed) $notice .= ' Removed ' . $removed . ' expired conversations from Trash.';
            } elseif (in_array($action, ['cancel','retry'], true)) {
                $queue->change($required('id'), $action);
                $notice = 'Queue updated.';
            } elseif ($action === 'clear' || $action === 'clearHistory') {
                $queue->clear($action === 'clearHistory');
                $notice = $action === 'clear' ? 'Captured messages cleared.' : 'Finished mail history cleared.';
            } else {
                throw new RuntimeException('Invalid mail action.', 400);
            }
        }
        return Connections::view($settings) + $queue->summary() + ['writable'=>Projects::mode() !== 'readonly', 'notice'=>$notice, 'canInherit'=>$parent !== ''];
    }
}
