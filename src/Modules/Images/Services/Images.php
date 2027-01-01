<?php
declare(strict_types=1);

/**
 * Inspect image dimensions and formats before preview or editing. Thumbnail generation
 * uses GD when available, and saves preserve the original format and check the revision.
 */
namespace FileMagician\Modules\Images\Services;

use FileMagician\Core\Storage\MetadataIndex;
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
        $format = $webp ? 'webp-' : 'png-';
        $key = hash('sha256', "v2\0$path\0$format");
        $slot = State::directory() . '/thumb-' . substr($key, 0, 2);
        // A cache hit still requires a readable, authorized source. Only trust
        // metadata that was already stable when the preview was generated.
        $started = time();
        clearstatcache(true, $path);
        $source = @fopen($path, 'rb');
        if (!$source) { \httpResCode(404); return; }
        $stat = fstat($source);
        $fingerprint = $stat ? MetadataIndex::fingerprint($key, $stat, $started) : null;
        $record = extension_loaded('gd') ? self::cachedPreview($slot, $key) : null;
        if ($fingerprint !== null && $fingerprint === ($record['fingerprint'] ?? null)) {
            $digest = $record['digest'];
        } else {
            $hash = hash_init('sha256');
            $read = hash_update_stream($hash, $source, self::MAX_BYTES + 1);
            if (!$stat || $read !== $stat['size'] || $read > self::MAX_BYTES) { \httpResCode(409); return; }
            $digest = hash_final($hash);
            if ($fingerprint !== null && ($record['digest'] ?? null) === $digest) {
                self::storePreview($slot, $key, $fingerprint, $digest, $record['bytes']);
            }
        }
        fclose($source);
        $variant = $format . $digest;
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

        $bytes = ($record['digest'] ?? null) === $digest ? $record['bytes'] : null;
        if ($bytes === null) {
            // Two generation locks bound GD memory across PHP workers. The same cache
            // slot always uses the same lock, so waiters can reuse the completed preview.
            try {
                $generation = State::lock('thumbnail-' . (hexdec($key[0]) % 2) . '.lock');
            } catch (RuntimeException) {
                // Keep the no-GD behavior if the private cache is read-only or full.
                header('Content-Type: ' . $image['mime']);
                readfile($path);
                return;
            }
            clearstatcache(true, $slot);
            $record = self::cachedPreview($slot, $key);
            $bytes = ($record['digest'] ?? null) === $digest ? $record['bytes'] : null;
        }
        if ($bytes === null) {
            if (connection_aborted()) return;
            // Allow for the compressed input, GD's truecolor raster, decoder scratch
            // space and the small output. A low-memory host can still serve cache hits.
            $size = @filesize($path);
            if ($size === false || $size > self::MAX_BYTES
                || !self::hasRoom(2 * $size + 6 * $image['width'] * $image['height'])) {
                \httpResCode(413);
                return;
            }
            $data = @file_get_contents($path, false, null, 0, $size + 1);
            if (!$data || strlen($data) !== $size || hash('sha256', $data) !== $digest) {
                \httpResCode(409);
                return;
            }
            $dimensions = @getimagesizefromstring($data);
            if (!$dimensions || self::exceedsLimits($dimensions) || $dimensions[0] !== $image['width'] || $dimensions[1] !== $image['height']
                || $dimensions['mime'] !== $image['mime']) {
                \httpResCode(409);
                return;
            }
            $bytes = self::encodePreview($data, $image, $webp);
            if (!$bytes) {
                unset($generation);
                header('Content-Type: ' . $image['mime']);
                echo $data;
                return;
            }
            if (connection_aborted()) return;
            self::storePreview($slot, $key, $fingerprint, $digest, $bytes);
        }
        unset($generation);
        header('Content-Type: ' . ($webp ? 'image/webp' : 'image/png'));
        echo $bytes;
    }

    private static function storePreview(string $slot, string $key, ?string $fingerprint, string $digest, string $bytes): void
    {
        $payload = ($fingerprint ?? str_repeat('-', 44)) . $digest . $bytes;
        $record = $key . hash('sha256', $payload) . $payload;
        if (strlen($record) <= self::SLOT_BYTES && !is_link($slot)) {
            // A read-only or full cache must not prevent delivery.
            @Storage::replaceStagedFile($slot . '.' . bin2hex(random_bytes(8)), $slot, $record, 0600);
        }
    }

    private static function cachedPreview(string $slot, string $key): ?array
    {
        if (is_link($slot) || !is_file($slot)) return null;
        $record = @file_get_contents($slot, false, null, 0, self::SLOT_BYTES + 1);
        if (!$record || strlen($record) > self::SLOT_BYTES || !str_starts_with($record, $key)) return null;
        if (strlen($record) <= 236 || hash('sha256', substr($record,128)) !== substr($record,64,64)) return null;
        return ['fingerprint'=>substr($record,128,44), 'digest'=>substr($record,172,64), 'bytes'=>substr($record,236)];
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

    private static function hasRoom(int $bytes): bool
    {
        $limit = ini_parse_quantity((string)ini_get('memory_limit'));
        return $limit <= 0 || memory_get_usage(true) + $bytes + 4194304 <= $limit;
    }

    /** Keep at most one encoded block alongside the request and decoded raster. */
    private static function decode(string $url): ?string
    {
        $comma = strpos($url, ',');
        if ($comma === false) return null;
        $end = strlen($url);
        if (!self::hasRoom(2 * intdiv(($end - $comma + 2) * 3, 4))) {
            throw new RuntimeException('Insufficient memory for this image.', 413);
        }
        $data = $carry = '';
        for ($offset = $comma + 1; $offset < $end; $offset += 65536) {
            if (connection_aborted()) throw new RuntimeException('Image save cancelled.', 409);
            $block = $carry . str_replace([" ", "\n", "\r", "\t"], '', substr($url, $offset, 65536));
            $final = $offset + 65536 >= $end;
            // Keep the last quartet until the end so padding cannot hide trailing data.
            $length = $final ? strlen($block) : max(0, intdiv(strlen($block) - 1, 4) * 4);
            $carry = substr($block, $length);
            $block = substr($block, 0, $length);
            if (!$final && str_contains($block, '=')) return null;
            $decoded = base64_decode($block, true);
            if ($decoded === false) return null;
            $data .= $decoded;
            if (strlen($data) > self::MAX_BYTES) throw new RuntimeException('Image exceeds 16 MiB.', 413);
        }
        return $data;
    }

    public static function save(Workspace $workspace, string $id, string $url, ?string $revision, ?array $scene = null): array
    {
        if (strlen($url) > 22369700) throw new RuntimeException('Image exceeds 16 MiB.', 413);
        $edits = new ImageEdits($workspace);
        $batch = new PublishBatch($workspace);
        $staged = $batch->imageRevision($id) !== null;
        $original = $staged ? ['mime'=>'image/png'] : self::inspect($workspace->file($id));
        $data = self::decode($url);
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
