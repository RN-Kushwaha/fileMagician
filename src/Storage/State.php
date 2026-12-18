<?php
declare(strict_types=1);

/**
 * Locate private workspace and account state for a checkout or hosted install. Validate
 * separation from the document root and open shared lock files.
 */
namespace FileMagician\Storage;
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
        return defined('FM_PACKAGED') ? FM_PUBLIC : dirname(__DIR__, 2);
    }

    public static function locationName(): string
    {
        return 'filemagician-' . substr(hash('sha256', self::project()), 0, 12);
    }

    private static function webRoot(): ?string
    {
        if (PHP_SAPI === 'cli') return null;
        $root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
        if (!$root || $root === '/' || !str_starts_with(FM_PUBLIC . '/', $root . '/')) {
            throw new RuntimeException('Cannot verify the document root.');
        }
        // An addon domain can itself be a child of the main public_html directory.
        if (preg_match('~^(.+?/(?:public_html|httpdocs|htdocs))(?:/|$)~i', $root, $match)) {
            return $match[1];
        }
        return $root;
    }

    public static function assertPrivate(string $path): void
    {
        $root = self::webRoot();
        if ($root && (str_starts_with($path . '/', $root . '/') || str_starts_with($root . '/', $path . '/'))) {
            throw new RuntimeException('Storage must be outside the web root.');
        }
    }

    private static function base(): string
    {
        $project = self::project();
        if (!defined('FM_PACKAGED')) return $project . '/storage';
        $root = self::webRoot();
        if (!$root) throw new RuntimeException('Set FILEMAGICIAN_ROOT and FILEMAGICIAN_STATE for CLI recovery.');
        $dir = dirname($root) . '/' . self::locationName();
        if (dirname($root) === '/' || is_link($dir)) throw new RuntimeException('Unsafe storage location.');
        return $dir;
    }

    public static function workspace(): string
    {
        $configured = getenv('FILEMAGICIAN_ROOT');
        if ($configured !== false && $configured !== '') return $configured;
        $file = self::directory() . '/workspace.txt';
        if (is_link($file)) throw new RuntimeException('Invalid workspace configuration.');
        if (is_file($file)) {
            $path = trim(file_get_contents($file));
            if ($path === '' || !str_starts_with($path, '/')) throw new RuntimeException('Workspace path must be absolute.');
            return $path;
        }
        return self::base() . '/files';
    }

    public static function directory(): string
    {
        $path = getenv('FILEMAGICIAN_STATE') ?: self::base() . '/state';
        if (!str_starts_with($path, '/') || is_link($path)) throw new RuntimeException('Invalid state path.');
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException('Cannot create state directory.');
        }
        $dir = realpath($path);
        $project = self::project();
        if (!$dir || $dir === '/' || $dir === $project || ($dir !== $project . '/storage/state' &&
            str_starts_with($dir, $project . '/')) || str_starts_with($project . '/', $dir . '/')) {
            throw new RuntimeException('Invalid state directory.');
        }
        self::assertPrivate($dir);
        return $dir;
    }

    /** Keep this handle open for the lifetime of the protected operation. */
    public static function lock(string $name, bool $write = true)
    {
        $file = @fopen(self::directory() . '/' . $name, 'c+b');
        if (!$file || !flock($file, $write ? LOCK_EX : LOCK_SH)) {
            throw new RuntimeException('Cannot lock private state.');
        }
        return $file;
    }
}
