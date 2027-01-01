<?php
declare(strict_types=1);

/**
 * Validate upload batches and reserve space before publishing each file. Name collisions
 * receive a numeric suffix so existing content survives.
 */
namespace FileMagician\Modules\Uploads\Services;

use FileMagician\Core\Storage\Storage;
use FileMagician\Modules\Files\Services\PublishBatch;
use FileMagician\Modules\Files\Services\Workspace;
use FileMagician\Modules\Images\Repositories\ImageEdits;
use FileMagician\Modules\Images\Services\Images;
use RuntimeException;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

final class Uploads
{
    public function __construct(private Workspace $workspace) {}

    private function describe(array $item, bool $compact = false): array
    {
        ['id'=>$id, 'metadata'=>$info] = $item;
        $file = ['id'=>$id, 'metadata'=>$info];
        if (!$compact) {
            $file += ['name'=>basename($id), 'size'=>$info['sizeByte'], 'url'=>\routeUrl('download', ['id'=>$id])];
        }
        if (!empty($item['thumbnail'])) {
            if ($compact) $file['thumbnail'] = true;
            else $file['thumbnailUrl'] = $file['url'] . '&thumbnail=1';
        }
        return $file;
    }

    public function listing(string $directory, bool $compact = false): array
    {
        return $this->describeListing($directory, $this->workspace->listing($directory, details:true, compact:$compact), $compact);
    }

    public function describeListing(string $directory, array $nodes, bool $compact): array
    {
        $files = [];
        $folders = [];
        $total = 0;
        foreach ($nodes as $item) {
            if ($item['type'] === 'file') {
                $file = $this->describe($item, $compact);
                $total += $file['metadata']['sizeByte'];
                $files[] = $file;
            } else {
                $folders[] = ['id'=>$item['id'], 'name'=>$item['text'], 'folder'=>true,
                    'metadata'=>$item['metadata']];
            }
        }
        $info = $this->workspace->metadata($directory);
        $info['totalFiles'] = count($files);
        $info['folderCount'] = count($folders);
        $info['sizeByte'] = $total;
        $info['size'] = Workspace::size($info['sizeByte']);
        return compact('files', 'folders', 'info');
    }

    public function receive(string $directory, array $upload, bool $stageUpload = false, ?array $scene = null): array
    {
        $names = (array) ($upload['name'] ?? []);
        $temporary = (array) ($upload['tmp_name'] ?? []);
        $errors = (array) ($upload['error'] ?? []);
        if (!$names) {
            throw new RuntimeException('No files received. Check the server upload limits.', 400);
        }
        $imageEdits = $scene ? new ImageEdits($this->workspace) : null;
        if (count($names) > 20) throw new RuntimeException('Too many files.', 413);
        if ($scene && count($names) !== 1) throw new RuntimeException('Save one editable image at a time.', 400);
        $validated = [];
        $bytes = 0;
        foreach ($names as $index => $name) {
            $tmp = $temporary[$index] ?? null;
            if (!is_string($name) || !is_string($tmp)
                || ($errors[$index] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
                throw new RuntimeException('Upload failed. Check the server upload limits.', 400);
            }
            $size = filesize($tmp);
            if ($size === false) throw new RuntimeException('Could not read uploaded file.', 400);
            if ($size > 50_000_000) {
                throw new RuntimeException('Maximum upload size is 50 MB.', 413);
            }
            Workspace::checkImport($name);
            $revision = null;
            if ($scene) {
                // PHP's upload temp name does not have the original extension.
                $image = @getimagesize($tmp);
                if (!$image || strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'png' || $image['mime'] !== 'image/png'
                    || Images::exceedsLimits($image, $size)) {
                    throw new RuntimeException('Choose a PNG within the image editor limits.', 415);
                }
                ImageEdits::checkDimensions($scene, $image);
                $revision = hash_file('sha256', $tmp);
                if ($revision === false) throw new RuntimeException('Could not read uploaded image.', 400);
            }
            $bytes += $size;
            $validated[] = [$name, $tmp, $size, $revision];
        }
        if (!$stageUpload) $this->workspace->reserveUpload($directory, $bytes, count($validated));

        $files = [];
        $batch = $stageUpload ? new PublishBatch($this->workspace) : null;
        $entries = [];
        foreach ($validated as [$name, $tmp, $size, $revision]) {
            $candidate = $name;
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $stem = pathinfo($name, PATHINFO_FILENAME);
            // Keep the compound project suffix so duplicate copies still open in the studio.
            if (str_ends_with(strtolower($name), '.fm.json')) {
                $stem = substr($name, 0, -8);
                $ext = 'fm.json';
            }
            for ($count = 1; ; $count++) {
                try {
                    $id = $this->workspace->child($directory, $candidate);
                    if ($batch && ($batch->queued($id) || isset($entries[strtolower($id)]))) {
                        throw new RuntimeException('That name is staged.', 409);
                    }
                    $target = $this->workspace->destination($directory, $candidate, !$batch);
                    break;
                } catch (RuntimeException $error) {
                    if ($error->getCode() !== 409 || $count > 1000) {
                        throw $error;
                    }
                    $candidate = $stem . " ($count)" . ($ext === '' ? '' : '.' . $ext);
                }
            }
            if ($batch) {
                $entries[strtolower($id)] = ['id'=>$id,'kind'=>'upload','before'=>null,'bytes'=>$size,'temporary'=>$tmp]
                    + ($scene ? ['imageEdit'=>true] : []);
                continue;
            }
            $stage = $this->workspace->storage->stage();
            try {
                if (!move_uploaded_file($tmp, $stage) || !@link($stage, $target)) {
                    throw new RuntimeException('Could not publish upload.', 409);
                }
            } finally {
                Storage::discard($stage);
            }
            $id = $this->workspace->child($directory, $candidate);
            $this->workspace->changed($id);
            \FileMagician\Core\Storage\Database::log('upload', $id);
            $file = $this->describe($this->workspace->fileDetails($id));
            if ($scene) {
                $file['revision'] = $revision;
                $file['sceneSaved'] = $imageEdits->record($id, $file['revision'], $scene);
            }
            $files[] = $file;
        }
        if ($batch) {
            $result = $batch->stageUploads(array_values($entries)) + ['staged'=>count($entries), 'uploaded'=>array_column($entries,'id')];
            if ($scene) {
                $id = $result['uploaded'][0];
                $result['revision'] = $batch->imageRevision($id);
                $result['sceneSaved'] = $imageEdits->record($id, $result['revision'], $scene);
            }
            return $result;
        }
        return compact('files');
    }
}
