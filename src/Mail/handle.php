<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

use FileMagician\Mail\Connections;
use FileMagician\Mail\DeliveryQueue;
use FileMagician\Mail\Transport;
use FileMagician\Storage\Projects;

if (Projects::mode() === 'local') define('FM_MAIL_FORCE_CAPTURE', true);
respond(static function () {
    $site = deployedFormSite(false);
    $dir = deployedFormDirectory($site);
    $queue = new DeliveryQueue($dir);
    $settings = Connections::load($dir);
    $root = workspace()->path('/');
    $parent = '';
    if ($root !== $site) {
        try {
            $parent = deployedFormDirectory($root);
        } catch (RuntimeException) {
            // A workspace may contain several document roots.
        }
    }
    $notice = '';
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['message'])) {
        if (!is_string($_GET['message'])) throw new RuntimeException('Choose a captured message.', 400);
        $job = $queue->get($_GET['message'], true);
        if ($job['state'] !== 'captured') throw new RuntimeException('Choose a captured message.', 404);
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
            if ($action === 'replay') {
                $job = $queue->get($required('id'), true);
                $target = Connections::mode($settings['connections'][$reference] ?? null);
                if ($job['state'] !== 'captured' || !$live || !in_array($target, ['mail','smtp'], true)) {
                    throw new RuntimeException('Select and confirm a live connection on a hosted site before replaying.', 400);
                }
            }
            $id = $queue->enqueue($required('to'), $job['subject'] ?? $required('subject','fileMagician delivery test'),
                $job['text'] ?? $required('text','This is a fileMagician transport test.'),
                $job['html'] ?? $required('html'), $reference, $live, $required('simulation'),
                attachment: $job['attachment'] ?? (isset($_POST['attachmentName'])
                    ? ['name'=>$required('attachmentName'),'bytes'=>$required('attachmentBytes')] : []));
            $notice = $queue->run('immediate', $id)['detail'];
        } elseif ($action === 'process') {
            $notice = $queue->run('manual', $queue->materializeIntake())['detail'] ?? 'No due jobs.';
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
});
