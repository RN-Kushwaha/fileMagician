<?php
declare(strict_types=1);

namespace FileMagician\Modules\Files\Controllers;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Core\Storage\WorkspacePaths;
use FileMagician\Modules\Activity\Services\Activity;
use FileMagician\Modules\Archives\Services\ArchiveExtractor;
use FileMagician\Modules\Archives\Services\BackupVerification;
use FileMagician\Modules\Archives\Services\ZipCreator;
use FileMagician\Modules\Files\Services\PublishBatch;
use FileMagician\Modules\Files\Services\WorkspaceSearch;
use FileMagician\Modules\Images\Repositories\ImageEdits;
use FileMagician\Modules\Images\Services\Images;
use FileMagician\Modules\Uploads\Services\Uploads;
use RuntimeException;
use Throwable;

final class FileController
{
    public static function dispatch(): never
    {
        session_write_close();
        if (($_GET['operation'] ?? '') === 'download_backup') {
            requireMethod('POST');
            try { (new ZipCreator(workspace()))->downloadBackup(); }
            catch (Throwable $error) { respond(static function () use ($error) { throw $error; }); }
            exit;
        }
        respond(function () {
            $operation = $_GET['operation'] ?? $_GET['action'] ?? '';
            $fs = workspace();
            $activity = new Activity($fs);
            if ($operation === 'search_workspace' || $operation === 'preview_replacements') {
                requireMethod('POST');
                $search = new WorkspaceSearch($fs);
                return $operation === 'search_workspace'
                    ? $search->search($_POST['q'] ?? '', ($_POST['kind'] ?? '') === 'text')
                    : $search->preview($_POST['q'] ?? '', $_POST['replacement'] ?? '');
            }
            if ($operation === 'publish_queue' || $operation === 'publish_preview') {
                requireMethod('GET');
                $batch = new PublishBatch($fs);
                return $operation === 'publish_queue' ? $batch->listing() : $batch->preview($_GET['token'] ?? '');
            }
            if ($operation === 'metadata') {
                requireMethod('GET');
                return $fs->metadata($_GET['id'] ?? '/');
            }
            if ($operation === 'get_image_edit') {
                requireMethod('GET');
                $id = $_GET['id'] ?? '';
                if (!is_string($id) || $id === '') throw new RuntimeException('Choose an image.', 400);
                $data = (new ImageEdits($fs))->open($id);
                $activity->track('open', $id);
                return $data;
            }
            if (in_array($operation, ['get_node', 'get_content'], true)) {
                $id = $_GET['id'] ?? '/';
                $root = $id === '#' && ($_GET['literal'] ?? '') !== '1';
                if ($operation === 'get_node' && isset($_GET['page'])) {
                    $directory = $root ? '/' : $id;
                    $details = ($_GET['details'] ?? '') === '1';
                    $page = $fs->page($directory, $details, $_GET['page'], $_GET['snapshot'] ?? null);
                    if ($details) {
                        $page += (new Uploads($fs))->describeListing($directory, $page['nodes'], true);
                        unset($page['nodes']);
                    }
                    if ($_GET['page'] === '0') $activity->track($details ? 'browse' : 'list', $directory);
                    return $page;
                }
                if ($operation === 'get_node' && ($_GET['details'] ?? '') === '1') {
                    $directory = $root ? '/' : $id;
                    $listing = (new Uploads($fs))->listing($directory, true);
                    if ($directory === '/') $listing['name'] = basename($fs->path('/'));
                    $activity->track('browse', $directory);
                    return $listing;
                }
                $result = $operation === 'get_content' ? $fs->content($id) : $fs->listing($root ? '/' : $id, $root);
                if ($operation === 'get_content') $activity->track(isset($result['info']) ? 'open' : 'browse', $id);
                else $activity->track('list', $root ? '/' : $id);
                return $result;
            }

            requireMethod('POST');
            if ($operation === 'save_content' && Projects::mode() === 'live') {
                throw new RuntimeException('Stage this text edit in Review & Publish.',403);
            }
            $id = $_POST['id'] ?? '/';
            $parent = $_POST['parent'] ?? '/';
            $name = $_POST['text'] ?? '';
            $result = match ($operation) {
                'save_content' => $fs->save($id, $_POST['content'] ?? null, !empty($_POST['newfile']), $_POST['revision'] ?? null),
                'stage_content' => (new PublishBatch($fs))->stageText($id, $_POST['content'] ?? null, !empty($_POST['newfile']), $_POST['revision'] ?? null, $_POST['staged'] ?? ''),
                'discard_staged' => (new PublishBatch($fs))->discard($_POST['token'] ?? ''),
                'publish_batch' => (new PublishBatch($fs))->publish($_POST['reviewed'] ?? ''),
                'rollback_batch' => (new PublishBatch($fs))->rollback($_POST['batch'] ?? ''),
                'stage_replacements' => (new WorkspaceSearch($fs))->stage($_POST['q'] ?? '', $_POST['replacement'] ?? '', $_POST['reviewed'] ?? ''),
                'verify_backup' => (new BackupVerification($fs))->restore($_FILES['backup'] ?? []),
                'save_image' => Images::save($fs, $id, $_POST['img'] ?? '', $_POST['revision'] ?? null,
                    ImageEdits::sceneUpload($_FILES['imageScene'] ?? null)),
                'create_node' => $fs->create($id, $name, ($_POST['type'] ?? '') !== 'file'),
                'rename_node' => $fs->transfer($id, WorkspacePaths::parent($id), $name),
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
        }, ($_GET['operation'] ?? $_GET['action'] ?? '') === 'get_node');
    }
}
