<?php
declare(strict_types=1);

namespace FileMagician\Modules\Files\Controllers;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Core\Jobs\WorkspaceJobs;
use FileMagician\Modules\Archives\Services\ArchiveJob;
use FileMagician\Core\Http\PreviewResponse;
use FileMagician\Core\Storage\WorkspacePaths;
use FileMagician\Modules\Activity\Services\Activity;
use FileMagician\Modules\Archives\Services\ArchiveExtractor;
use FileMagician\Modules\Archives\Services\BackupVerification;
use FileMagician\Modules\Archives\Services\ZipCreator;
use FileMagician\Modules\Files\Services\PublishBatch;
use FileMagician\Modules\Files\Services\Workspace;
use FileMagician\Modules\Files\Services\WorkspaceSearch;
use FileMagician\Modules\Images\Repositories\ImageEdits;
use FileMagician\Modules\Images\Services\Images;
use FileMagician\Modules\Uploads\Services\Uploads;
use RuntimeException;
use Throwable;

final class FileController
{
    private static function jobField(string $key): string
    {
        $field = $_POST[$key] ?? '';
        if (!is_string($field) || strlen($field) > 32) throw new RuntimeException('Invalid job field.', 400);
        return $field;
    }

    public static function dispatch(): never
    {
        session_write_close();
        $operation = $_GET['operation'] ?? '';
        if (in_array($operation, ['job_status','job_step','job_cancel','job_start','job_download'], true)) {
            requireMethod('POST');
            header('Cache-Control: no-store');
            if ($operation !== 'job_download') respond(static function () use ($operation) {
                $jobs = new WorkspaceJobs();
                $id = self::jobField('job');
                $kind = self::jobField('kind');
                return match ($operation) {
                    'job_start'=>$jobs->start($kind, ArchiveJob::fields($kind, $_POST), $_FILES['backup'] ?? null),
                    'job_status'=>$jobs->status($id === '' ? null : $id),
                    'job_step'=>$jobs->step($id),
                    'job_cancel'=>$jobs->cancel($id),
                };
            });
        }
        if ($operation === 'download_backup' || $operation === 'job_download') {
            requireMethod('POST');
            // Use a scoped workspace instead of the request-wide instance during a slow download.
            try {
                $backup = $operation === 'job_download' ? (new WorkspaceJobs())->download(self::jobField('job'))
                    : (new ZipCreator(Workspace::configured(readOnly:true)))->backup();
            }
            catch (Throwable $error) { respond(static function () use ($error) { throw $error; }); }
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="filemagician-backup-' . gmdate('Ymd-His') . '.zip"');
            header('Content-Length: ' . $backup['bytes']);
            try { fpassthru($backup['stream']); }
            finally { fclose($backup['stream']); }
            exit;
        }
        respond(function () {
            $operation = $_GET['operation'] ?? $_GET['action'] ?? '';
            if ($operation === 'search_workspace' || $operation === 'preview_replacements') {
                requireMethod('POST');
                $search = new WorkspaceSearch(Workspace::configured(readOnly: true));
                return $operation === 'search_workspace'
                    ? $search->search($_POST['q'] ?? '', ($_POST['kind'] ?? '') === 'text')
                    : $search->preview($_POST['q'] ?? '', $_POST['replacement'] ?? '');
            }
            // Scope the lock to reading the snapshot, before JSON encoding or network output.
            $fs = in_array($operation, ['get_node','get_content','publish_queue','publish_preview','metadata','get_image_edit'], true)
                ? Workspace::configured(readOnly: true) : workspace();
            $activity = new Activity($fs);
            if ($operation === 'publish_queue' || $operation === 'publish_preview') {
                requireMethod('GET');
                $batch = new PublishBatch($fs);
                if ($operation === 'publish_queue') return $batch->listing();
                return new PreviewResponse($batch->openPreview($_GET['token'] ?? ''), ['content','base'], base64:true);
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
                if ($operation === 'get_content') {
                    $result = $fs->content($id, encodeText: false);
                    $activity->track(isset($result['info']) ? 'open' : 'browse', $id);
                    return ($result['editable'] ?? false) ? new PreviewResponse($result, ['content'], base64:true) : $result;
                }
                $result = $fs->listing($root ? '/' : $id, $root);
                $activity->track('list', $root ? '/' : $id);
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
