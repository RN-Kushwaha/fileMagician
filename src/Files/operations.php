<?php
declare(strict_types=1);

/**
 * Translate file API requests into workspace operations. Listing and content reads
 * accept GET, while every mutation requires a verified POST.
 */
if (!defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}
use FileMagician\Archives\ArchiveExtractor;
use FileMagician\Archives\ZipCreator;
use FileMagician\Images\Images;
use FileMagician\Files\Workspace;

respond(function () {
    $operation = $_GET['operation'] ?? $_GET['action'] ?? '';
    $fs = workspace();
    $activity = new FileMagician\Storage\Activity($fs);
    if ($operation === 'metadata') {
        requireMethod('GET');
        return $fs->metadata($_GET['id'] ?? '/');
    }
    if (in_array($operation, ['get_node', 'get_content'], true)) {
        $id = $_GET['id'] ?? '/';
        $result = $operation === 'get_content' ? $fs->content($id) : $fs->listing($id === '#' ? '/' : $id, $id === '#');
        if ($operation === 'get_content') $activity->track(isset($result['info']) ? 'open' : 'browse', $id);
        else $activity->track('list', $id === '#' ? '/' : $id);
        return $result;
    }

    requireMethod('POST');
    $id = $_POST['id'] ?? '/';
    $parent = $_POST['parent'] ?? '/';
    $name = $_POST['text'] ?? '';
    $result = match ($operation) {
        'save_content' => $fs->save($id, $_POST['content'] ?? null, !empty($_POST['newfile']), $_POST['revision'] ?? null),
        'save_image' => Images::save($fs, $id, $_POST['img'] ?? '', $_POST['revision'] ?? null),
        'create_node' => $fs->create($id, $name, ($_POST['type'] ?? '') !== 'file'),
        'rename_node' => $fs->transfer($id, Workspace::parent($id), $name),
        'permissions' => $fs->permissions($id, $_POST['mode'] ?? '', $_POST['expected'] ?? ''),
        'delete_node' => $fs->remove($id),
        'move_node', 'copy_node' => $fs->transfer($id, $parent, $_POST['text'] ?? basename($id), $operation === 'copy_node'),
        'extract' => (new ArchiveExtractor($fs))->extract($_POST['directory'] ?? '/', $id),
        'compress' => (new ZipCreator($fs))->create($_POST['directory'] ?? '/', $name, $_POST['names'] ?? ''),
        default => throw new RuntimeException('Unsupported operation.', 400),
    };
    $action = match ($operation) {
        'save_content' => 'save', 'save_image' => 'image_save', 'create_node' => 'create',
        'rename_node' => 'rename', 'delete_node' => 'delete', 'move_node' => 'move', 'copy_node' => 'copy',
        default => $operation,
    };
    if (in_array($action, ['create','compress'], true)) $activity->track($action, $result['id']);
    elseif ($action === 'extract') $activity->track($action, $fs->child($_POST['directory'] ?? '/', $id));
    else $activity->track($action, $id, $result['id'] ?? '');
    return $result;
});
