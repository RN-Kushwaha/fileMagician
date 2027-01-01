<?php
declare(strict_types=1);

/**
 * Locate the managed workspace and private state for a checkout or hosted install. Validate
 * separation from the document root and open shared lock files.
 */
namespace FileMagician\Core\Storage;

use FileMagician\Core\Configuration\Config;
use FileMagician\Core\Configuration\SettingsRepository;
use FileMagician\Core\Configuration\Projects;
use RuntimeException;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

final class State
{
    /** The installation path is also the stable key for upgrades and recovery. */
    public static function project(): string
    {
        return defined('FM_PACKAGED') ? FM_PUBLIC : dirname(__DIR__, 3);
    }

    public static function locationName(): string
    {
        return 'filemagician-' . substr(hash('sha256', self::project()), 0, 12);
    }

    public static function siteRoot(): ?string
    {
        if (PHP_SAPI === 'cli') return null;
        $root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
        if (!$root || $root === '/' || !str_starts_with(FM_PUBLIC . '/', $root . '/')) {
            throw new RuntimeException('Cannot verify the document root.');
        }
        return $root;
    }

    private static function webRoot(): ?string
    {
        $root = self::siteRoot();
        // State must stay private even if this domain is inside another web root.
        if ($root && preg_match('~^(.+?/(?:public_html|httpdocs|htdocs))(?:/|$)~i', $root, $match)) {
            return $match[1];
        }
        return $root;
    }

    public static function assertPrivate(string $path): void
    {
        $root = self::webRoot();
        $candidate = strtolower(rtrim($path,'/')) . '/';
        $web = $root === null ? null : strtolower(rtrim($root,'/')) . '/';
        if ($web !== null && (str_starts_with($candidate,$web) || str_starts_with($web,$candidate))) {
            throw new RuntimeException('Storage must be outside the web root.');
        }
    }

    private static function base(): string
    {
        $project = self::project();
        if (!defined('FM_PACKAGED')) return $project . '/storage';
        $root = self::webRoot();
        if (!$root) throw new RuntimeException('Set FM_ROOT and FM_STATE for CLI recovery.');
        $dir = dirname($root) . '/' . self::locationName();
        if (dirname($root) === '/' || is_link($dir)) throw new RuntimeException('Unsafe storage location.');
        return $dir;
    }

    public static function configPath(): ?string
    {
        // Packaged CLI runs have no web document root. Recovery keeps its explicit environment settings.
        if (PHP_SAPI === 'cli' && defined('FM_PACKAGED')) return null;
        return self::base() . '/filemagician.ini';
    }

    public static function workspace(): string
    {
        if (($stage = StageLocation::root()) !== null) return $stage;
        if (($project = Projects::root()) !== null) return $project;
        if ($link = ActiveRelease::link()) return ActiveRelease::target($link);
        if (($configured = self::workspaceOverride()) !== '') return $configured;
        if ($selection = self::workspaceSelection()) return $selection['path'];
        if (defined('FM_LOCAL_DEV') && ($configured = getenv('FM_DEV_WORKSPACE'))) return $configured;
        $file = self::directory() . '/workspace.txt';
        if (is_link($file)) throw new RuntimeException('Invalid workspace configuration.');
        if (is_file($file)) {
            $path = trim(file_get_contents($file));
            if ($path === '' || !str_starts_with($path, '/')) throw new RuntimeException('Workspace path must be absolute.');
            return $path;
        }
        if (defined('FM_LOCAL_DEV')) return self::siteRoot();
        $legacy = self::base() . '/files';
        if (!defined('FM_PACKAGED') || is_dir($legacy)) return $legacy;
        return self::siteRoot();
    }

    public static function workspaceOverride(): string
    {
        return (string) Config::get('FM_ROOT');
    }

    public static function canChooseWorkspace(): bool
    {
        return self::workspaceOverride() === '' && (defined('FM_PACKAGED') || self::developmentHome() !== null);
    }

    public static function developmentHome(): ?string
    {
        if (!defined('FM_LOCAL_DEV') || defined('FM_PACKAGED')) return null;
        $configured = getenv('FM_DEV_HOME');
        $path = $configured ? realpath($configured) : false;
        return $path && $path !== '/' && is_dir($path) ? $path : null;
    }

    private static function workspaceSelection(): ?array
    {
        $selection = SettingsRepository::read('config.workspace');
        if ($selection === null) return null;
        if (!is_string($selection['path'] ?? null) || !str_starts_with($selection['path'], '/')
            || !is_string($selection['version'] ?? null)) {
            throw new RuntimeException('Invalid workspace selection.');
        }
        return $selection;
    }

    /** Change the token namespace after each switch, including a switch back. */
    public static function workspaceVersion(): string
    {
        if (StageLocation::id()) return "stage:" . StageLocation::version() . ":" . Projects::version();
        if ($link = ActiveRelease::link()) return ActiveRelease::version($link);
        if (($project = Projects::version()) !== null) return $project;
        if (self::canChooseWorkspace() && ($selection = self::workspaceSelection())) return $selection['version'];
        if (defined('FM_LOCAL_DEV') && self::workspaceOverride() === '') return self::workspace();
        return '';
    }

    /** Refuse to follow filesystem changes that redirect a saved selection. */
    public static function assertWorkspaceSelection(string $path): void
    {
        if (StageLocation::id()) { StageLocation::verify($path); return; }
        if (Projects::root() !== null) {
            Projects::verifyRoot($path);
            return;
        }
        if (self::canChooseWorkspace() && self::workspaceSelection() !== null && realpath($path) !== $path) {
            throw new RuntimeException('The saved workspace folder is no longer available. Choose a folder in Settings.', 400);
        }
    }

    /** Validate a workspace selection before publishing it. */
    public static function chooseWorkspace(mixed $mode, mixed $folder): string
    {
        if (!self::canChooseWorkspace()) throw new RuntimeException('The workspace is managed by the server configuration.', 403);
        $home = self::developmentHome();
        $site = self::siteRoot();
        $path = match ($mode) {
            'site' => self::browseFolder($site, ''),
            'home' => $home ? self::browseFolder($home, '') : throw new RuntimeException('The home folder is available only in local development.', 400),
            'folder' => is_string($folder) && $folder !== '' ? self::browseFolder($home ?? $site, $folder) : null,
            default => null,
        };
        if (!$path || !is_writable($path)) {
            throw new RuntimeException('Choose an existing readable and writable folder.', 400);
        }
        $state = self::directory();
        if (stat($path)['dev'] !== stat($state)['dev']
            || str_starts_with($state . '/', $path . '/') || str_starts_with($path . '/', $state . '/')) {
            throw new RuntimeException('The workspace and private state must be separate and on the same filesystem.', 400);
        }
        return $path;
    }

    private static function browseFolder(string $root, mixed $relative): string
    {
        if (!is_string($relative) || strlen($relative) > 2048 || substr_count($relative, '/') >= 32) {
            throw new RuntimeException('Choose a folder within the browser root.', 400);
        }
        $path = $root;
        foreach ($relative === '' ? [] : explode('/', $relative) as $name) {
            WorkspacePaths::checkName($name);
            $path .= '/' . $name;
            if (is_link($path)) throw new RuntimeException('Choose a folder without symbolic links.', 400);
        }
        $resolved = realpath($path);
        if (!$resolved || !is_dir($resolved) || !is_readable($resolved) || !is_executable($resolved)
            || !self::isBrowsableFolder($resolved, $root, self::directory())) {
            throw new RuntimeException('Choose an existing accessible folder.', 400);
        }
        return $resolved;
    }

    public static function projectBoundary(): string
    {
        $override = self::workspaceOverride();
        $root = $override === '' ? self::developmentHome() ?? self::siteRoot() : realpath($override);
        if (!$root || $root === '/') throw new RuntimeException('The project approval folder is unavailable.', 503);
        return $root;
    }

    public static function projectFolder(mixed $relative): string
    {
        if (!is_string($relative) || $relative === '') throw new RuntimeException('Enter a folder path relative to the project approval folder.', 400);
        return self::browseFolder(self::projectBoundary(), $relative === '.' ? '' : $relative);
    }

    /** Show immediate subfolders only. Never return absolute paths or files. */
    public static function workspaceFolders(mixed $relative): array
    {
        if (!self::canChooseWorkspace()) throw new RuntimeException('The workspace is managed by the server configuration.', 403);
        return self::foldersWithin(self::developmentHome() ?? self::siteRoot(), $relative);
    }

    public static function projectFolders(mixed $relative): array
    {
        if (Projects::managed()) throw new RuntimeException('Approved projects are managed by the server configuration.', 403);
        return self::foldersWithin(self::projectBoundary(), $relative);
    }

    private static function foldersWithin(string $root, mixed $relative): array
    {
        $path = self::browseFolder($root, $relative);
        $state = self::directory();
        $folders = [];
        foreach (new \FilesystemIterator($path) as $entry) {
            $name = $entry->getFilename();
            if ($entry->isLink() || !$entry->isDir() || !$entry->isReadable()
                || !is_executable($entry->getPathname()) || !self::isBrowsableFolder($entry->getPathname(), $root, $state)) continue;
            try {
                WorkspacePaths::checkName($name);
            } catch (RuntimeException) {
                continue;
            }
            $folders[] = $name;
            if (count($folders) >= 5000) throw new RuntimeException('This folder has too many subfolders to list.', 413);
        }
        natcasesort($folders);
        return ['folders'=>array_values($folders)];
    }

    private static function isBrowsableFolder(string $path, string $root, string $state): bool
    {
        return WorkspacePaths::isSiteWorkspace($path, $root)
            && !str_starts_with(strtolower($path) . '/', strtolower($state) . '/');
    }

    /** Atomically save the selection while the caller holds the configuration lock. */
    public static function saveWorkspace(string $path, ?string $mode = null): void
    {
        $version = bin2hex(random_bytes(16));
        SettingsRepository::save('config.workspace', compact('path', 'version'), $mode);
    }

    private static function assertPrivateState(string $path): void
    {
        self::assertPrivate($path);
        foreach (['FM_FORM_ROOT','FM_ROOT'] as $key) {
            $configured = Config::get($key);
            $root = $configured ? (realpath($configured) ?: $configured) : null;
            if ($root && str_starts_with(strtolower($path) . '/', strtolower(rtrim($root,'/')) . '/')) {
                throw new RuntimeException('State must be outside the site and workspace.', 503);
            }
        }
    }

    public static function directory(): string
    {
        $path = Config::get('FM_STATE') ?: self::base() . '/state';
        if (!str_starts_with($path, '/') || preg_match('~(?:^|/)\.{1,2}(?:/|$)~D', $path) || is_link($path)) {
            throw new RuntimeException('Invalid state path.');
        }
        $ancestor = rtrim($path,'/');
        while (($parent = realpath($ancestor)) === false && $ancestor !== '/') $ancestor = dirname($ancestor);
        if ($parent === false) throw new RuntimeException('Cannot verify the private state directory.');
        $candidate = rtrim($parent,'/') . substr($path,strlen(rtrim($ancestor,'/')));
        self::assertPrivateState($candidate);
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException('Cannot create state directory.');
        }
        $dir = realpath($path);
        $project = self::project();
        if (!$dir || $dir === '/' || $dir === $project || ($dir !== $project . '/storage/state' &&
            str_starts_with($dir, $project . '/')) || str_starts_with($project . '/', $dir . '/')) {
            throw new RuntimeException('Invalid state directory.');
        }
        if ($dir !== $candidate) self::assertPrivateState($dir);
        if (fileperms($dir) & 0077) throw new RuntimeException('Check private storage permissions.', 503);
        return $dir;
    }

    /** Keep the handle while working. Only nonblocking callers can receive null on contention. */
    public static function lock(string $name, bool $write = true, bool $wait = true)
    {
        $file = @fopen(self::directory() . '/' . $name, 'c+b');
        if (!$file) throw new RuntimeException('Cannot lock private state.');
        $mode = $write ? LOCK_EX : LOCK_SH;
        if (!flock($file, $wait ? $mode : ($mode | LOCK_NB), $blocked)) {
            fclose($file);
            if (!$wait && $blocked) return null;
            throw new RuntimeException('Cannot lock private state.');
        }
        return $file;
    }
}
