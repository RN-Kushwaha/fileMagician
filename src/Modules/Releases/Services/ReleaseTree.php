<?php
declare(strict_types=1);

namespace FileMagician\Modules\Releases\Services;

use FileMagician\Core\Configuration\Config;
use FileMagician\Core\Storage\WorkspacePaths;
use RuntimeException;

/** A bounded, file-only view shared by planning, comparison, publish and recovery. */
final class ReleaseTree
{
    private array $protected;
    private int $device;
    public readonly string $policy;
    private const SKIP = ['node_modules','vendor','cache','caches','storage','logs','tmp','uploads','backups',
        'sessions','config','secrets','credentials','database','databases','db.php','database.php','wp-config-sample.php','wp-config.php','wp-content-cache','data','persistent','runtime'];

    public function __construct(private readonly string $live, private readonly ?\Closure $check = null)
    {
        $this->device = stat($live)['dev'];
        $this->protected = WorkspacePaths::applicationPaths($live);
        foreach (explode(',', (string)Config::get('FM_RELEASE_EXCLUDES')) as $path) {
            $path = trim($path, " \t/");
            if ($path === '') continue;
            foreach (explode('/', $path) as $part) {
                if ($part === '' || $part === '.' || $part === '..' || str_contains($part, '\\')) {
                    throw new RuntimeException('Use relative paths in FM_RELEASE_EXCLUDES.', 409);
                }
            }
            $this->protected[] = "$live/$path";
        }
        foreach ($this->protected as &$path) $path = strtolower(substr($path, strlen($live)+1));
        sort($this->protected, SORT_STRING);
        $this->policy = self::digest($this->protected);
    }

    public function excluded(string $id): bool
    {
        if (WorkspacePaths::isApplicationAsset($this->live . '/' . $id)) return true;
        $key = strtolower($id);
        foreach ($this->protected as $path) {
            if (WorkspacePaths::inside($key, $path)) return true;
        }
        foreach (explode('/', $key) as $part) {
            if (str_starts_with($part, '.') || in_array($part, self::SKIP, true)
                || preg_match('/(?:^fm-preview-|(?:^|[._-])(?:config|settings|secrets?|credentials|passwords?|private|backup)(?:[._-]|$)|\.(?:env|ini|pem|key|jks|keystore|p12|pfx|sql|sqlite3?|db|bak|log|zip|tar|gz|tgz|bz2|xz|7z|rar|dump)(?:-wal|-shm|-journal)?$)/D', $part)) return true;
        }
        return false;
    }

    public static function sensitive(string $text): bool
    {
        return str_contains($text, "\0") || preg_match('//u', $text) !== 1
                || preg_match('/(?:(?:sk-|AIza|ghp_|github_pat_)[a-z0-9_-]{16,}|BEGIN [^\r\n]*PRIVATE KEY|(?:bearer|basic)\s+[a-z0-9_+\/.-]{6,}|:\/\/[^\s\/:@]+:[^\s\/@]+@|(?:pass(?:word|wd)|db[_-]?pass|secret|private[_-]?key|aws[_-]?access[_-]?key[_-]?id|api[_-]?key|token|authorization|database_url|db_user)[\x22\x27\s]*[:=])/i', $text) !== 0;
    }

    public function scan(string $root): array
    {
        return $this->walk($root, true);
    }

    /** Unsigned inventory for scheduling hash work. Never a publish revision. */
    public function inventory(string $root): array
    {
        return $this->walk($root, false);
    }

    private function walk(string $root, bool $hash): array
    {
        clearstatcache(true);
        $identity = $this->rootIdentity($root);
        $mode = fileperms($root) & 0777;
        $files = $skipped = $dirs = [];
        $visited = $bytes = $pathBytes = 0;
        $limit = self::limit();
        $walk = function (string $prefix) use (&$walk, $root, $limit, $hash, &$files, &$dirs, &$skipped, &$visited, &$bytes, &$pathBytes): void {
            foreach (new \FilesystemIterator($root . '/' . $prefix) as $item) {
                if ($this->check) ($this->check)();
                $id = $prefix . $item->getFilename();
                $pathBytes += strlen($id);
                if ($pathBytes > 2097152) throw new RuntimeException('Snapshot paths exceed 2 MiB. Exclude large folders.', 413);
                if (++$visited > 10000 || substr_count($id, '/') >= 32 || strlen($id) > 2048) {
                    throw new RuntimeException('Site exceeds the 10,000-entry or path limit. Exclude large folders.', 413);
                }
                if (!preg_match('//u', $id)) throw new RuntimeException('Use UTF-8 filenames to create a release.', 400);
                if ($this->excluded($id)) {
                    $skipped[] = $id;
                    continue;
                }
                WorkspacePaths::checkName($item->getFilename());
                $path = $item->getPathname();
                $stat = @lstat($path);
                $type = $stat ? $stat['mode'] & 0170000 : 0;
                if (!$stat || $stat['dev'] !== $this->device || $type === 0120000 || !is_readable($path) || realpath($path) !== $path) {
                    throw new RuntimeException("Exclude linked, mounted or unreadable item before continuing: $id", 409);
                }
                if ($type === 0040000) {
                    $dirs[$id] = $stat['mode'] & 0777;
                    $walk($id . '/');
                } else {
                    if ($type !== 0100000 || $stat['nlink'] !== 1) {
                        throw new RuntimeException("Exclude linked or special file: $id", 409);
                    }
                    $files[$id] = $hash ? $this->fingerprint($path, $id, $stat)
                        : ['size'=>$stat['size'], 'mode'=>$stat['mode'] & 0777];
                    $bytes += $files[$id]['size'];
                    if ($bytes > $limit) throw new RuntimeException('Snapshot exceeds the configured quota.', 507);
                }
            }
        };
        try {
            $walk('');
        } finally {
            // Release the recursive closure and its captured manifest immediately.
            $walk = null;
        }
        if ($identity !== $this->rootIdentity($root)) throw self::changed();
        ksort($files, SORT_STRING);
        ksort($dirs, SORT_STRING);
        sort($skipped, SORT_STRING);
        $revision = $hash ? self::revision($files, $dirs, $mode, $skipped) : null;
        return compact('files','dirs','skipped','bytes','revision','mode');
    }

    private function rootIdentity(string $root): int
    {
        clearstatcache(true);
        $stat = @lstat($root);
        if (!$stat || $stat['dev'] !== $this->device || realpath($root) !== $root || !is_dir($root)) throw self::changed();
        return $stat['ino'];
    }

    /** Files, directory permissions and exclusions must be in canonical path order. */
    public static function revision(array $files, array $dirs, int $mode, array $skipped = []): string
    {
        return self::digest([$files, $dirs, $skipped, $mode]);
    }

    public static function digest(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }

    public static function limit(): int
    {
        return (int)(Config::get('FM_QUOTA_BYTES') ?: 1073741824);
    }

    /** Check every parent, including missing destinations, before touching a live path. */
    public function path(string $root, string $id, bool $createParents = false): string
    {
        if (strlen($id) > 2048 || substr_count($id, '/') >= 32) throw new RuntimeException('Path too deep or long.', 413);
        if ($this->excluded($id)) throw new RuntimeException('A release path is now excluded. Review the site configuration.', 409);
        clearstatcache(true);
        $parts = explode('/', $id);
        $name = array_pop($parts);
        WorkspacePaths::checkName($name);
        $path = $root;
        if (realpath($path) !== $path || !is_dir($path)) throw self::changed();
        foreach ($parts as $part) {
            WorkspacePaths::checkName($part);
            $path .= '/' . $part;
            if (is_link($path)) throw self::changed();
            if ($createParents && !file_exists($path) && (!@mkdir($path, 0755) || !chmod($path, 0755))) throw new RuntimeException('Cannot create release folder.', 507);
            if (file_exists($path) && (!is_dir($path) || realpath($path) !== $path || stat($path)['dev'] !== $this->device)) throw self::changed();
        }
        $file = "$path/$name";
        if (is_link($file)) throw self::changed();
        if (file_exists($file)) {
            $stat = lstat($file);
            if (!is_file($file) || realpath($file) !== $file || $stat['nlink'] !== 1 || $stat['dev'] !== $this->device) {
                throw new RuntimeException("Cannot release a link, special file or folder as a file: $id", 409);
            }
        }
        return $file;
    }

    public function inspect(string $root, string $id): ?array
    {
        $path = $this->path($root, $id);
        if (!file_exists($path)) return null;
        $before = @lstat($path);
        if (!$before) throw self::changed();
        return $this->fingerprint($path, $id, $before);
    }

    private function fingerprint(string $path, string $id, array $before): array
    {
        if ($before['size'] > 134217728) throw new RuntimeException("Exclude files larger than 128 MiB: $id", 413);
        $hash = @hash_file('sha256', $path);
        clearstatcache(true, $path);
        $after = @lstat($path);
        if (!$hash || !$after || $after['ino'] !== $before['ino'] || $after['size'] !== $before['size']
            || $after['ctime'] !== $before['ctime'] || $after['dev'] !== $this->device || $after['nlink'] !== 1
            || $after['mode'] !== $before['mode'] || realpath($path) !== $path) throw self::changed();
        return ['hash'=>$hash, 'size'=>$before['size'], 'mode'=>$before['mode'] & 0777];
    }

    public static function changed(): RuntimeException
    {
        return new RuntimeException('Files changed or a path is unsafe. Refresh the comparison before continuing.', 409);
    }

    public static function copy(string $source, string $target, array $expected, int $mode): void
    {
        self::writeCopy($source, $target, $expected['size'], $mode);
        if (hash_file('sha256', $target) !== $expected['hash']) throw self::changed();
    }

    /** Only for unpublished drafts. Staging verifies the complete tree before marking it ready. */
    public static function copyDraft(string $source, string $target, int $size): void
    {
        self::writeCopy($source, $target, $size, 0600);
    }

    private static function writeCopy(string $source, string $target, int $size, int $mode): void
    {
        if (is_link($source) || !is_file($source) || realpath($source) !== $source || stat($source)['nlink'] !== 1) throw self::changed();
        $input = @fopen($source, 'rb');
        if (!$input) throw self::changed();
        $output = @fopen($target, 'xb');
        if (!$output) {
            fclose($input);
            throw new RuntimeException('Cannot open a release file. Check permissions and disk space.', 507);
        }
        try {
            $bytes = stream_copy_to_stream($input, $output, $size + 1);
            if ($bytes !== $size || !fflush($output) || !chmod($target, $mode)) throw self::changed();
        } finally {
            fclose($input);
            fclose($output);
        }
    }
}
