<?php
declare(strict_types=1);

/**
 * Inspect image dimensions and formats before preview or editing. Thumbnail generation
 * uses GD when available, and saves preserve the original format and check the revision.
 */
namespace FileMagician\Images;

use FileMagician\Files\Workspace;
use RuntimeException;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

final class Images
{
    private const TYPES = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'ico', 'bmp'];

    public static function inspect(string $path): ?array
    {
        if (!in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::TYPES, true)) {
            return null;
        }
        if (filesize($path) > 16777216) return null;
        $size = @getimagesize($path);
        if (!$size || $size[0] * $size[1] > 12000000 || max($size[0], $size[1]) > 8192
            || !in_array($size['mime'], ['image/png','image/jpeg','image/webp','image/gif','image/bmp','image/vnd.microsoft.icon'], true)) {
            return null;
        }
        return ['width' => $size[0], 'height' => $size[1], 'mime' => $size['mime']];
    }

    public static function thumbnail(string $path, array $image): void
    {
        header('Content-Type: image/png');
        if (extension_loaded('gd') && ($source = @imagecreatefromstring(file_get_contents($path)))) {
            $scale = min(1, 80 / max($image['width'], $image['height']));
            $preview = imagescale($source, max(1, (int) round($scale * $image['width'])),
                max(1, (int) round($scale * $image['height'])));
            imagesavealpha($preview, true);
            imagepng($preview);
        } else {
            header('Content-Type: ' . $image['mime']);
            readfile($path);
        }
    }

    public static function save(Workspace $workspace, string $id, string $url, ?string $revision): array
    {
        if (strlen($url) > 22369700) throw new RuntimeException('Image exceeds 16 MiB.', 413);
        $original = self::inspect($workspace->file($id));
        $data = base64_decode(explode(',', $url, 2)[1] ?? '', true);
        $size = $data ? @getimagesizefromstring($data) : false;
        if (!$original || !$size || $size['mime'] !== $original['mime']
            || !in_array($original['mime'], ['image/png','image/jpeg','image/webp'], true)) {
            throw new RuntimeException('The image format does not match the original.', 415);
        }
        if (strlen($data) > 16777216 || $size[0] * $size[1] > 12000000 || max($size[0], $size[1]) > 8192) {
            throw new RuntimeException('Image exceeds editing limits.', 413);
        }
        $workspace->replace($id, $data, $revision);
        return ['success' => 'Image saved.', 'revision' => hash('sha256', $data)];
    }
}
