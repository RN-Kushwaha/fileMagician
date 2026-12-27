<?php
declare(strict_types=1);

namespace FileMagician\Modules\MediaLibrary\Services;

use FileMagician\Core\Configuration\Config;
use FileMagician\Core\Configuration\Projects;
use FileMagician\Core\Storage\MediaCatalogCache;
use FileMagician\Core\Storage\State;
use RuntimeException;

/** Discover the installation, shared and project collections from server-owned roots. */
final class MediaLibrary
{
    private const LIMIT = 500;
    private const DEPTH = 6;

    private static function root(string $source): ?string
    {
        $builtin = defined('FM_PACKAGED') ? FM_PUBLIC . '/library' : State::project() . '/library/builtin';
        if ($source === 'builtin') {
            return is_dir($builtin) && realpath($builtin) === $builtin ? $builtin : null;
        }
        if ($source === 'shared') {
            $configured = Config::get('FILEMAGICIAN_LIBRARY');
            $shared = $configured ?: State::directory() . '/library';
            if (!str_starts_with($shared, '/') || !is_dir($shared) || is_link($shared)
                || !($root = realpath($shared)) || $root === '/') {
                if ($configured) throw new RuntimeException('Check the shared media directory setting.', 503);
                return null;
            }
            State::assertPrivate($root);
            return $root;
        }
        if ($source !== 'project') return null;
        // Never scan a parent workspace while browsing an account sandbox or a project picker.
        if (Projects::id() !== null ? ($_GET['scope'] ?? '') === 'account' : Projects::enabled()) return null;
        $folder = State::workspace() . '/library';
        if (!is_dir($folder) || is_link($folder) || realpath($folder) === $builtin) return null;
        return workspace()->path('library');
    }

    public static function validPath(string $relative): bool
    {
        return strlen($relative) <= 512 && substr_count($relative, '/') <= self::DEPTH
            && preg_match('~^(?!\.)(?!.*?/\.)[^\\\\\p{Cc}]+$~uD', $relative) === 1
            && !str_starts_with($relative, '/') && !str_contains($relative, '//');
    }

    /** Use the same path checks for the catalog and for direct media requests. */
    private static function resolve(string $source, string $root, string $relative): ?string
    {
        if (!self::validPath($relative)) return null;
        $file = $root . '/' . $relative;
        if (realpath($file) !== $file || is_link($file)) return null;
        if ($source === 'project') {
            try {
                if (workspace()->path('library/' . $relative) !== $file) return null;
            } catch (RuntimeException) {
                return null;
            }
        }
        return $file;
    }

    /** Breadth-first traversal bounds both folder depth and work spent on unrelated files. */
    private static function files(string $source, string $root, bool &$limited): \Generator
    {
        $folders = [''];
        $budget = 3000;
        while ($folders) {
            $folder = array_shift($folders);
            $handle = @opendir($root . '/' . $folder);
            if (!$handle) continue;
            try {
                while (($name = readdir($handle)) !== false) {
                    if ($name === '.' || $name === '..') continue;
                    if (--$budget < 0) {
                        $limited = true;
                        return;
                    }
                    $relative = $folder . $name;
                    $file = self::resolve($source, $root, $relative);
                    if (!$file) continue;
                    if (is_dir($file)) {
                        if (substr_count($relative, '/') < self::DEPTH) $folders[] = $relative . '/';
                        continue;
                    }
                    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                    if (!isset(MediaFile::TYPES[$ext]) || !is_file($file) || !($stat = @stat($file)) || $stat['nlink'] !== 1) continue;
                    $revision = implode('-', [$stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']]);
                    yield $relative => [$file, $ext, $revision];
                }
            } finally {
                closedir($handle);
            }
        }
    }

    /** Match template families by folder and filename prefix. Other files use a path-based ID. */
    private static function templateLabel(string $folder, string $stem, string $ext): ?string
    {
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $stem)) return null;
        $prefix = match ($folder) {
            'Animated graphics'=>'animated-svg-', 'Brand marks'=>'brand-logo-', 'Brand wordmarks'=>'horizontal-logo-',
            'Editorial'=>'blog-cover-', 'Empty states'=>'empty-state-', 'Error pages'=>'404-',
            'Feature graphics'=>'feature-', 'Heroes and banners'=>'hero-banner-', 'Portfolio'=>'portfolio-',
            'Portraits'=>'people-', 'Products'=>'product-', 'Reviewer avatars'=>'avatar-', 'Services'=>'service-',
            'Videos'=>'studio-', default=>null,
        };
        if ($folder === 'Brand marks' && str_starts_with($stem, 'site-logo-')) $prefix = 'site-logo-';
        if (!$prefix || !str_starts_with($stem, $prefix)) return null;
        $type = match ($folder) {
            'Animated graphics','Brand wordmarks'=>'svg', 'Videos'=>'webm', default=>'webp',
        };
        if ($ext !== $type) return null;
        return $folder === 'Videos' ? $stem : substr($stem, strlen($prefix));
    }

    private static function scan(string $source, string $root, string $scope): array
    {
        $items = [];
        $limited = false;
        foreach (self::files($source, $root, $limited) as $relative => [$file, $ext, $revision]) {
            if (count($items) >= self::LIMIT) {
                $limited = true;
                break;
            }
            $info = MediaFile::inspect($file, $ext, installation:$source === 'builtin');
            if (!$info) continue;
            $folder = dirname($relative);
            $stem = pathinfo($relative, PATHINFO_FILENAME);
            $label = $source === 'builtin' && str_ends_with($relative, '.' . $ext)
                ? self::templateLabel($folder, $stem, $ext) : null;
            $id = $label !== null ? $stem
                : 'media-' . substr(hash('sha256', $source . "\0" . $scope . "\0" . $relative), 0, 24);
            $name = ucwords(str_replace(['-','_'], ' ', $label ?? $stem));
            $items[] = $info + [
                'id'=>$id, 'path'=>($info['video'] ? 'video/' : 'img/') . $id . '.' . $ext,
                'preset'=>$label !== null, 'name'=>preg_replace('/\b3d\b/i', '3D', $name),
                'category'=>$folder === '.' ? ($info['video'] ? 'Videos' : 'Images') : $folder,
                'source'=>$source, 'file'=>$relative, 'revision'=>$revision,
            ];
        }
        return compact('items', 'limited');
    }

    public static function catalog(bool $refresh = false): array
    {
        $items = [];
        $limited = false;
        $notices = [];
        foreach (['builtin','shared','project'] as $source) {
            try {
                $root = self::root($source);
                if ($root === null) continue;
                $scope = $source === 'project' ? (Projects::id() ?? hash('sha256', $source . "\0" . $root)) : '';
                $collection = MediaCatalogCache::remember($root, $source . ':' . $scope, $refresh,
                    static fn() => self::scan($source, $root, $scope));
                array_push($items, ...$collection['items']);
                $limited = $limited || $collection['limited'];
            } catch (RuntimeException) {
                $label = $source === 'builtin' ? 'Installation' : ucfirst($source);
                $notices[] = $label . ' media unavailable. Check the directory and its permissions.';
            }
        }
        usort($items, static fn($a,$b) => strnatcasecmp($a['file'],$b['file']));
        if ($limited) $notices[] = 'Library scan limit reached. Use up to 500 files per collection.';
        return ['items'=>$items, 'notice'=>implode(' ', $notices)];
    }

    public static function open(mixed $source, mixed $relative): array
    {
        $root = is_string($source) ? self::root($source) : null;
        if (!$root || !is_string($relative)) throw new RuntimeException();
        $file = self::resolve($source, $root, $relative);
        if (!$file || !is_file($file) || (@stat($file)['nlink'] ?? 0) !== 1) throw new RuntimeException();
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $info = MediaFile::inspect($file, $ext, true, $source === 'builtin');
        if (!$info) throw new RuntimeException();
        return [$file, $info];
    }
}
