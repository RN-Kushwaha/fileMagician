<?php
declare(strict_types=1);

namespace FileMagician\Modules\Images\Repositories;

use FileMagician\Core\Http\JsonBudget;
use FileMagician\Core\Storage\Storage;
use FileMagician\Modules\Files\Services\PublishBatch;
use FileMagician\Modules\Files\Services\Workspace;
use RuntimeException;
use Throwable;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) { http_response_code(404); exit; }

/** Keep editable layers private and associate them with the exact saved raster revision. */
final class ImageEdits
{
    private const SCENE_LIMIT = 16777216;
    private const RECENT_LIMIT = 10;
    private readonly string $directory;

    public function __construct(private readonly Workspace $workspace)
    {
        $this->directory = $workspace->storage->imageEdits();
        if (is_link($this->directory)) throw new RuntimeException('Invalid private image storage.');
    }

    public static function sceneUpload(?array $file): ?array
    {
        if ($file === null) return null;
        $path = $file['tmp_name'] ?? null;
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
            throw new RuntimeException('Could not upload editable layers. Check the server upload limits.', 400);
        }
        $text = file_get_contents($path, false, null, 0, self::SCENE_LIMIT + 1);
        if ($text === false || strlen($text) > self::SCENE_LIMIT) {
            throw new RuntimeException('Editable layers exceed 16 MiB.', 413);
        }
        JsonBudget::check($text, 50000);
        $scene = json_decode($text, true, 64);
        $width = $scene['width'] ?? null;
        $height = $scene['height'] ?? null;
        if (($scene['format'] ?? null) !== 'fileMagician-1' || !is_int($width) || !is_int($height)
            || !is_array($scene['layers'] ?? null) || count($scene['layers']) > 500) {
            throw new RuntimeException('Invalid image project.', 400);
        }
        return compact('text', 'width', 'height');
    }

    public static function checkDimensions(?array $scene, array $size): void
    {
        if ($scene && ($scene['width'] !== $size[0] || $scene['height'] !== $size[1])) {
            throw new RuntimeException('Canvas dimensions do not match the image.', 400);
        }
    }

    private function path(string $id): string
    {
        return $this->directory . '/' . hash('sha256', $id) . '.json';
    }

    private function read(string $path, int $limit): ?string
    {
        if (is_link($path) || !is_file($path)) return null;
        $text = file_get_contents($path, false, null, 0, $limit + 1);
        return is_string($text) && strlen($text) <= $limit ? $text : null;
    }

    private function write(string $path, string $text): void
    {
        $temp = $this->workspace->storage->stage();
        try {
            if (file_put_contents($temp, $text) !== strlen($text) || !rename($temp, $path)) {
                throw new RuntimeException('Could not save private image edits.');
            }
        } finally {
            Storage::discard($temp);
        }
    }

    /** Raster saves stay usable even if the optional private layer copy cannot be written. */
    public function record(string $id, string $revision, ?array $scene): bool
    {
        $saved = $scene === null;
        try {
            if (!is_dir($this->directory) && !mkdir($this->directory, 0700)) {
                throw new RuntimeException('Cannot create private image storage.');
            }
            if ($scene) {
                $text = $revision . "\n" . $scene['text'];
                $path = $this->path($id);
                $this->workspace->storage->reserve(max(0, strlen($text) - (is_file($path) ? filesize($path) : 0)), is_file($path) ? 0 : 1);
                $this->write($path, $text);
                $saved = true;
            }
            $recent = array_filter($this->index(), static fn(array $row): bool => $row['path'] !== $id);
            array_unshift($recent, ['path'=>$id, 'at'=>time()]);
            $this->write($this->directory . '/recent.json', json_encode(array_slice($recent, 0, self::RECENT_LIMIT), JSON_THROW_ON_ERROR));
        } catch (Throwable $error) {
            error_log($error->getMessage());
        }
        return $saved;
    }

    private function index(): array
    {
        return json_decode($this->read($this->directory . '/recent.json', 65536) ?? '[]', true, flags:JSON_THROW_ON_ERROR);
    }

    public function open(string $id): array
    {
        $pending = (new PublishBatch($this->workspace))->imageRevision($id);
        if ($pending !== null) {
            $data = ['type'=>'png', 'info'=>['mime'=>'image/png', 'revision'=>$pending], 'staged'=>true];
        } else {
            $data = $this->workspace->content($id);
        }
        if (isset($data['info']['mime'])) {
            $text = $this->read($this->path($id), self::SCENE_LIMIT + 65);
            if ($text && str_starts_with($text, $data['info']['revision'] . "\n")) $data['scene'] = substr($text, 65);
        }
        if ($pending !== null && !isset($data['scene'])) {
            throw new RuntimeException('Publish this staged image before reopening it.', 409);
        }
        return $data;
    }

    public function recent(): array
    {
        $rows = $this->index();
        $db = $this->workspace->storage->db;
        if ($db && count($rows) < self::RECENT_LIMIT) {
            $rows = [...$rows, ...$db->run("SELECT path, max(at) AS at FROM activity_logs
                WHERE scope=? AND action='image_save' AND status=200 GROUP BY path ORDER BY at DESC, max(id) DESC LIMIT 10",
                [$db->scope])->fetchAll()];
        }
        $batch = new PublishBatch($this->workspace);
        $recent = [];
        foreach ($rows as $row) {
            $id = $row['path'];
            if (isset($recent[$id])) continue;
            $staged = $batch->imageRevision($id) !== null;
            if (!$staged) {
                try { $this->workspace->file($id); }
                catch (RuntimeException) { continue; }
            }
            $recent[$id] = $row + ['staged'=>$staged];
        }
        return array_slice(array_values($recent), 0, self::RECENT_LIMIT);
    }
}
