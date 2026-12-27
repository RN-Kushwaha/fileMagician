<?php
declare(strict_types=1);

namespace FileMagician\Core\Storage;

use RuntimeException;

/** Shared path policy for project selection, workspace operations and request decoding. */
final class WorkspacePaths
{
    public static function inside(string $path, string $dir): bool
    {
        return $path === $dir || str_starts_with($path, rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }

    public static function isPrivateFormPath(string $path): bool
    {
        return preg_match('~(?:^|/)\.filemagician-forms-[a-f0-9]{64}(?:/|$)~i', $path) === 1;
    }

    /** Exclude the installed app while leaving its neighboring website files editable. */
    public static function applicationPaths(string $root): array
    {
        $config = State::configPath();
        $paths = $config !== null && self::inside($config, $root) ? [$config] : [];
        if (!defined('FM_PACKAGED')) return $paths;
        $app = State::project();
        if ($app !== $root) return self::inside($app, $root) ? [...$paths, $app] : $paths;
        return [...$paths, ...array_map(static fn(string $item): string => $app . '/' . $item, [
            'index.php', '.htaccess', 'LICENSE.txt', 'THIRD-PARTY-LICENSES.txt',
            'favicon.ico', 'favicon-32x32.png', 'favicon-512x512.png', 'apple-touch-icon.png',
            'images/logo.png', 'assets/' . FM_BUILD_ID, 'library/.htaccess',
        ])];
    }

    public static function isSiteWorkspace(string $path, string $site): bool
    {
        if (!self::inside($path, $site) || self::isPrivateFormPath($path)) return false;
        foreach (self::applicationPaths($site) as $protected) {
            if (self::inside(strtolower($path), strtolower($protected))) return false;
        }
        return true;
    }

    public static function checkName(string $name): void
    {
        if (str_starts_with(strtolower($name), '.filemagician-stage-') || strlen($name) > 255 || in_array(strtolower($name), ['', '.', '..', '.git', '.gitkeep'], true)
            || strpbrk($name, "/\\") !== false || preg_match('/[[:cntrl:]]/u', $name) !== 0) {
            throw new RuntimeException('Invalid file or folder name.', 400);
        }
    }

    public static function parent(string $id): string
    {
        return dirname($id) === '.' ? '/' : dirname($id);
    }
}
