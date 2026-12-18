<?php
declare(strict_types=1);

/**
 * Validate upload batches and reserve space before publishing each file. Name collisions
 * receive a numeric suffix so existing content survives.
 */
namespace FileMagician\Uploads;

use FileMagician\Files\Workspace;
use FileMagician\Storage\Storage;
use FileMagician\Images\Images;
use RuntimeException;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

final class Uploads
{
    public function __construct(private Workspace $workspace) {}

    private function describe(string $id): array
    {
        $path = $this->workspace->file($id);
        $url = \routeUrl('download', ['id'=>$id]);
        $info = $this->workspace->metadata($id);
        $file = ['id' => $id, 'name' => basename($id), 'size' => $info['sizeByte'], 'url' => $url, 'metadata' => $info];
        if (Images::inspect($path)) {
            $file['thumbnailUrl'] = $url . '&thumbnail=1';
        }
        return $file;
    }

    public function listing(string $directory): array
    {
        $files = [];
        $folders = [];
        foreach ($this->workspace->listing($directory) as $item) {
            if ($item['type'] === 'file') {
                $files[] = $this->describe($item['id']);
            } else {
                $folders[] = ['id'=>$item['id'], 'name'=>$item['text'], 'folder'=>true,
                    'metadata'=>$this->workspace->metadata($item['id'])];
            }
        }
        $info = $this->workspace->metadata($directory);
        $info['totalFiles'] = count($files);
        $info['folderCount'] = count($folders);
        $info['sizeByte'] = array_sum(array_column($files, 'size'));
        $info['size'] = Workspace::size($info['sizeByte']);
        return compact('files', 'folders', 'info');
    }

    public function receive(string $directory, array $upload): array
    {
        $files = [];
        if (empty($upload['name'])) {
            throw new RuntimeException('No files received. Check the server upload limits.', 400);
        }
        if (count((array) $upload['name']) > 20) throw new RuntimeException('Too many files.', 413);
        foreach ((array) $upload['name'] as $index => $name) {
            $tmp = ((array) $upload['tmp_name'])[$index];
            if (((array) $upload['error'])[$index] !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
                throw new RuntimeException('Upload failed. Check the server upload limits.', 400);
            }
            if (filesize($tmp) > 50_000_000) {
                throw new RuntimeException('Maximum upload size is 50 MB.', 413);
            }
            Workspace::checkImport($name);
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
                    $target = $this->workspace->destination($directory, $candidate);
                    break;
                } catch (RuntimeException $error) {
                    if ($error->getCode() !== 409 || $count > 1000) {
                        throw $error;
                    }
                    $candidate = $stem . " ($count)" . ($ext === '' ? '' : '.' . $ext);
                }
            }
            $this->workspace->storage->reserve(filesize($tmp));
            $stage = $this->workspace->storage->stage();
            try {
                if (!move_uploaded_file($tmp, $stage) || !@link($stage, $target)) {
                    throw new RuntimeException('Could not publish upload.', 409);
                }
            } finally {
                Storage::discard($stage);
            }
            $id = $this->workspace->child($directory, $candidate);
            \FileMagician\Storage\Database::log('upload', $id);
            $files[] = $this->describe($id);
        }
        return compact('files');
    }
}
