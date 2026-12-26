<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

use FileMagician\Pages\FormStorage;
use FileMagician\Storage\Projects;

session_write_close();
header('Cache-Control: no-store');
respond(static function () {
    $folder = $_GET['folder'] ?? '';
    if (!is_string($folder)) throw new RuntimeException('Choose a site folder.', 400);
    $site = workspace()->path($folder);
    if (!is_dir($site)) throw new RuntimeException('Choose a folder.', 400);
    $dir = FormStorage::directory($site);
    $writable = Projects::mode() !== 'readonly';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $id = $_POST['id'] ?? null;
        $action = $_POST['action'] ?? null;
        if (!is_string($id) || !preg_match('/^\d{10}-[a-f0-9]{24}(?:-read)?$/D', $id)
            || !in_array($action, ['read','unread','delete'], true)) {
            throw new RuntimeException('Invalid submission or action.', 400);
        }
        $file = $dir . '/' . $id . '.json';
        if (!is_file($file) || is_link($file)) throw new RuntimeException('Submission changed. Refresh the inbox.', 409);
        if ($action === 'delete') {
            if (!unlink($file)) throw new RuntimeException('Cannot remove this submission.', 503);
        } else {
            $target = $dir . '/' . preg_replace('/-read$/D', '', $id) . ($action === 'read' ? '-read' : '') . '.json';
            if (file_exists($target) || is_link($target) || !rename($file, $target)) {
                throw new RuntimeException('Submission changed. Refresh the inbox.', 409);
            }
        }
    }
    if (!is_dir($dir) && !is_file($site . '/forms.php')) {
        throw new RuntimeException('No forms.php here. Choose the folder where you uploaded your exported site.', 404);
    }
    $filter = $_GET['filter'] ?? 'all';
    $ids = [];
    if (is_dir($dir)) {
        foreach (new FilesystemIterator($dir) as $file) {
            $id = $file->getBasename('.json');
            if (!$file->isLink() && $file->isFile() && $file->getExtension() === 'json'
                && preg_match('/^\d{10}-[a-f0-9]{24}(?:-read)?$/D', $id)
                && ($filter !== 'unread' || !str_ends_with($id, '-read'))) $ids[] = $id;
        }
    }
    rsort($ids, SORT_STRING);
    $read = static function (string $id) use ($dir): ?array {
        $path = $dir . '/' . $id . '.json';
        if (is_link($path)) return null;
        $text = @file_get_contents($path, false, null, 0, 1048576);
        if ($text === false) return null; // Concurrent deletion or read-state change.
        return json_decode($text, true, 16, JSON_THROW_ON_ERROR);
    };
    if (($_GET['list'] ?? '') === 'signups') {
        $emails = [];
        foreach ($ids as $id) {
            $entry = $read($id);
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
        $entry = $read($id);
        if (!$entry) continue;
        $items[] = ['id'=>$id, 'read'=>str_ends_with($id, '-read')] + $entry;
    }
    return ['items'=>$items,'page'=>$page,'pages'=>$pages,'total'=>count($ids),'writable'=>$writable];
});
