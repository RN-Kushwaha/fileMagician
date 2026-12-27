<?php
declare(strict_types=1);

namespace FileMagician\Core\Storage;

/** Cache discovery only. Delivery always resolves and inspects the requested file again. */
final class MediaCatalogCache
{
    private const TTL = 300;
    private const MAX_BYTES = 4194304;

    private static function name(string $root): string
    {
        return 'media-' . hash('sha256', $root);
    }

    public static function remember(string $root, string $scope, bool $refresh, callable $scan): array
    {
        $name = self::name($root);
        $file = State::directory() . "/$name.json";
        $lock = State::lock("$name.lock");
        clearstatcache(true, $file);
        if (!$refresh && !is_link($file) && is_file($file) && filesize($file) <= self::MAX_BYTES) {
            $age = time() - filemtime($file);
            if ($age >= 0 && $age < self::TTL) {
                $cache = json_decode((string)@file_get_contents($file), true);
                if (($cache['scope'] ?? null) === $scope && is_array($cache['items'] ?? null)
                    && is_bool($cache['limited'] ?? null)) return $cache;
            }
        }

        $cache = ['scope'=>$scope] + $scan();
        $json = json_encode($cache, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > self::MAX_BYTES || !Storage::replaceStagedFile(
            $file . '.' . bin2hex(random_bytes(8)), $file, $json, 0600
        )) {
            @unlink($file);
            error_log('Could not cache media discovery.');
        }
        return $cache;
    }

    /** Serialize invalidation with concurrent scans so a stale result cannot be published afterwards. */
    public static function invalidate(string $root): void
    {
        $name = self::name($root);
        $file = State::directory() . "/$name.json";
        // A failed cache cleanup must never turn an already committed edit into a failed edit.
        try {
            $lock = State::lock("$name.lock");
            clearstatcache(true, $file);
            if (is_file($file) && !@unlink($file)) error_log('Could not clear media discovery cache.');
        } catch (\RuntimeException $error) {
            error_log($error->getMessage());
        }
    }
}
