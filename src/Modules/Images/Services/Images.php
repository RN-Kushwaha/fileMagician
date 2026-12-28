<?php
declare(strict_types=1);

/**
 * Inspect image dimensions and formats before preview or editing. Thumbnail generation
 * uses GD when available, and saves preserve the original format and check the revision.
 */
namespace FileMagician\Modules\Images\Services;

use FileMagician\Core\Storage\State;
use FileMagician\Core\Storage\Storage;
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
    private const SLOT_BYTES = 32768;
    private const MAX_BYTES = 16_777_216;

    public static function exceedsLimits(array $dimensions, int $bytes = 0): bool
    {
        [$width, $height] = $dimensions;
        return $bytes > self::MAX_BYTES || $width * $height > 12_000_000 || max($width, $height) > 8192;
    }

    public static function supports(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::TYPES, true);
    }

    public static function inspect(string $path): ?array
    {
        if (!self::supports($path)) {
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

    /** Call only after authorizing and inspecting the source. No user path is used as a cache filename. */
    public static function thumbnail(string $path, array $image, bool $webp = false, bool $conditional = false): void
    {
        $webp = $webp && function_exists('imagewebp');
        $digest = @hash_file('sha256', $path);
        if (!$digest) { \httpResCode(404); return; }
        $variant = ($webp ? 'webp-' : 'png-') . $digest;
        if ($conditional) {
            header('ETag: "' . $variant . '"');
            if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === '"' . $variant . '"') {
                \httpResCode(304);
                return;
            }
        }
        if (!extension_loaded('gd')) {
            header('Content-Type: ' . $image['mime']);
            readfile($path);
            return;
        }

        // Direct-mapped slots cap private storage at 256 x 32 KiB. Collisions are misses.
        $key = hash('sha256', "v1\0$path\0$variant");
        $slot = State::directory() . '/thumb-' . substr($key, 0, 2);
        $bytes = self::cachedPreview($slot, $key);
        if ($bytes === null) {
            $data = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
            if (!$data || strlen($data) > self::MAX_BYTES || hash('sha256', $data) !== $digest) {
                \httpResCode(409);
                return;
            }
            $dimensions = @getimagesizefromstring($data);
            if (!$dimensions || $dimensions[0] !== $image['width'] || $dimensions[1] !== $image['height']
                || $dimensions['mime'] !== $image['mime']) {
                \httpResCode(409);
                return;
            }
            $bytes = self::encodePreview($data, $image, $webp);
            if (!$bytes) {
                header('Content-Type: ' . $image['mime']);
                echo $data;
                return;
            }
            $record = $key . hash('sha256', $bytes) . $bytes;
            if (strlen($record) <= self::SLOT_BYTES && !is_link($slot)) {
                // A read-only or full cache must not prevent delivery.
                @Storage::replaceStagedFile($slot . '.' . bin2hex(random_bytes(8)), $slot, $record, 0600);
            }
        }
        header('Content-Type: ' . ($webp ? 'image/webp' : 'image/png'));
        echo $bytes;
    }

    private static function cachedPreview(string $slot, string $key): ?string
    {
        if (is_link($slot) || !is_file($slot)) return null;
        $record = @file_get_contents($slot, false, null, 0, self::SLOT_BYTES + 1);
        if (!$record || strlen($record) > self::SLOT_BYTES || !str_starts_with($record, $key)) return null;
        $bytes = substr($record, 128);
        return $bytes !== '' && hash('sha256', $bytes) === substr($record, 64, 64) ? $bytes : null;
    }

    private static function encodePreview(string $data, array $image, bool $webp): ?string
    {
        $source = @imagecreatefromstring($data);
        if (!$source) return null;
        $scale = min(1, 80 / max($image['width'], $image['height']));
        $preview = imagescale($source, max(1, (int) round($scale * $image['width'])),
            max(1, (int) round($scale * $image['height'])));
        unset($source);
        if (!$preview) return null;
        imagesavealpha($preview, true);
        ob_start();
        try {
            $ok = $webp ? imagewebp($preview, null, 85) : imagepng($preview);
            return $ok ? ob_get_contents() : null;
        } finally {
            ob_end_clean();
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
