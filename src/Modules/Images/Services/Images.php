<?php
declare(strict_types=1);

/**
 * Inspect image dimensions and formats before preview or editing. Thumbnail generation
 * uses GD when available, and saves preserve the original format and check the revision.
 */
namespace FileMagician\Modules\Images\Services;

use FileMagician\Modules\Files\Services\PublishBatch;
use FileMagician\Modules\Files\Services\Workspace;
use FileMagician\Modules\Images\Repositories\ImageEdits;
use RuntimeException;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

final class Images
{
    private const TYPES = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'ico', 'bmp'];
    private const MAX_BYTES = 16_777_216;

    public static function exceedsLimits(array $dimensions, int $bytes = 0): bool
    {
        [$width, $height] = $dimensions;
        return $bytes > self::MAX_BYTES || $width * $height > 12_000_000 || max($width, $height) > 8192;
    }

    public static function inspect(string $path): ?array
    {
        if (!in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::TYPES, true)) {
            return null;
        }
        if (filesize($path) > self::MAX_BYTES) return null;
        $size = @getimagesize($path);
        if (!$size || self::exceedsLimits($size)
            || !in_array($size['mime'], ['image/png','image/jpeg','image/webp','image/gif','image/bmp','image/vnd.microsoft.icon'], true)) {
            return null;
        }
        return ['width' => $size[0], 'height' => $size[1], 'mime' => $size['mime']];
    }

    public static function thumbnail(string $path, array $image, bool $webp = false): void
    {
        header('Content-Type: image/png');
        if (extension_loaded('gd') && ($source = @imagecreatefromstring(file_get_contents($path)))) {
            $scale = min(1, 80 / max($image['width'], $image['height']));
            $preview = imagescale($source, max(1, (int) round($scale * $image['width'])),
                max(1, (int) round($scale * $image['height'])));
            imagesavealpha($preview, true);
            if ($webp && function_exists('imagewebp')) {
                header('Content-Type: image/webp');
                imagewebp($preview, null, 85);
            } else {
                imagepng($preview);
            }
        } else {
            header('Content-Type: ' . $image['mime']);
            readfile($path);
        }
    }

    public static function save(Workspace $workspace, string $id, string $url, ?string $revision, ?array $scene = null): array
    {
        if (strlen($url) > 22369700) throw new RuntimeException('Image exceeds 16 MiB.', 413);
        $edits = new ImageEdits($workspace);
        $batch = new PublishBatch($workspace);
        $staged = $batch->imageRevision($id) !== null;
        $original = $staged ? ['mime'=>'image/png'] : self::inspect($workspace->file($id));
        $data = base64_decode(explode(',', $url, 2)[1] ?? '', true);
        $size = $data ? @getimagesizefromstring($data) : false;
        if (!$original || !$size || $size['mime'] !== $original['mime']
            || !in_array($original['mime'], ['image/png','image/jpeg','image/webp'], true)) {
            throw new RuntimeException('The image format does not match the original.', 415);
        }
        if (self::exceedsLimits($size, strlen($data))) {
            throw new RuntimeException('Image exceeds editing limits.', 413);
        }
        ImageEdits::checkDimensions($scene, $size);
        if ($staged) $batch->updateStagedImage($id, $data, $revision);
        else $workspace->replace($id, $data, $revision);
        $revision = hash('sha256', $data);
        return ['success'=>'Image saved.', 'revision'=>$revision, 'staged'=>$staged,
            'sceneSaved'=>$edits->record($id, $revision, $scene)];
    }
}
