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
        if ($app !== $root && self::inside($app, $root)) return [...$paths, $app];
        if (!self::inside($root, $app)) return $paths;
        // Protect the parent directories from removal and per-directory overrides,
        // while allowing the site to share each directory with the manager.
        foreach ([
            'index.php', '.htaccess', 'LICENSE.txt', 'THIRD-PARTY-LICENSES.txt',
            'favicon.ico', 'favicon-32x32.png', 'favicon-512x512.png', 'apple-touch-icon.png',
            'images/logo.png', 'library/.htaccess', 'assets/.htaccess',
            'assets/css/.htaccess', 'assets/js/.htaccess', 'assets/img/.htaccess',
        ] as $item) {
            $path = $app . '/' . $item;
            if (self::inside($path, $root)) $paths[] = $path;
        }
        return $paths;
    }

    /** Match installed assets even when a workspace starts inside assets/. */
    public static function isApplicationAsset(string $path): bool
    {
        if (!defined('FM_PACKAGED') || !str_starts_with($path, FM_PUBLIC . '/')) return false;
        return preg_match('~^assets/(?:js|css|img)/fm-[a-z0-9_-]+\.[a-f0-9]{16}\.(?:js|css|png)(?:/|$)~iD',
            substr($path, strlen(FM_PUBLIC) + 1)) === 1;
    }

    public static function isSiteWorkspace(string $path, string $site): bool
    {
        if (!self::inside($path, $site) || self::isPrivateFormPath($path) || self::isApplicationAsset($path)) return false;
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
