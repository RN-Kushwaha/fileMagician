<?php
declare(strict_types=1);

namespace FileMagician\Modules\Server\Services;

use FileMagician\Core\Storage\State;
use FileMagician\Core\Storage\StorageManager;
use FileMagician\Modules\Server\Providers\ReleaseDownload;
use RuntimeException;
use Throwable;

/** Only index.php changes in place. Hashed browser files are immutable and shared by past releases. */
final class UpdateInstaller
{
    private static function cli(): string
    {
        return PHP_SAPI === 'cli-server' || PHP_SAPI === 'cli' ? PHP_BINARY : PHP_BINDIR . '/php';
    }

    public static function supported(): bool
    {
        return defined('FM_PACKAGED') && defined('FM_UPDATE_KEY') && FM_UPDATE_KEY !== ''
            && defined('FM_RECOVERY_KEY') && FM_RECOVERY_KEY !== '' && defined('FM_KEY_GENERATION') && FM_KEY_GENERATION > 0
            && FM_BUILD_KIND === 'tag' && PHP_OS_FAMILY !== 'Windows' && function_exists('curl_init')
            && extension_loaded('zip') && function_exists('sodium_crypto_sign_verify_detached')
            && function_exists('link') && function_exists('proc_open') && function_exists('proc_terminate')
            && function_exists('proc_get_status') && function_exists('proc_close') && function_exists('fsync')
            && (!ini_get('opcache.enable') || (function_exists('opcache_invalidate') && !ini_get('opcache.restrict_api')))
            && @is_executable(self::cli()) && is_writable(FM_PUBLIC);
    }

    private static function trustedKeys(): array
    {
        return ['recovery'=>FM_RECOVERY_KEY, 'release'=>FM_UPDATE_KEY, 'generation'=>FM_KEY_GENERATION];
    }

    private static function journal(): string
    {
        return State::locationName() . '-pending-update.json';
    }

    /** Stop a request that arrived while an uncommitted version was on disk. */
    public static function recoverInterrupted(): void
    {
        $pending = State::directory() . '/' . self::journal();
        if (!is_file($pending)) return;
        header('Cache-Control: no-store');
        http_response_code(503);
        try {
            $lock = State::lock('app-update.lock');
            self::rollback();
        } catch (RuntimeException $error) {
            error_log($error->getMessage());
            exit('Application update recovery stopped. Ask the site administrator to check the server log and private application backup.');
        } finally {
            if (isset($lock)) fclose($lock);
        }
        exit('Application update in progress or recovered. Reload this page.');
    }

    public static function install(mixed $tag): array
    {
        if (!self::supported()) throw new RuntimeException('Use a signed, packaged installation on a supported host.', 409);
        $lock = State::lock('app-update.lock');
        try {
            $status = UpdateCheck::cached();
            if (!is_string($tag) || !($status['installable'] ?? false) || $tag !== $status['tag']) {
                throw new RuntimeException('Check for a newer signed release before installing.', 409);
            }
            $root = State::directory();
            $entry = FM_PUBLIC . '/index.php';
            $old = self::current($entry);
            if (stat($root)['dev'] !== stat(FM_PUBLIC)['dev'] || realpath(FM_PUBLIC) !== FM_PUBLIC) {
                throw new RuntimeException('Atomic updates require private state on the same filesystem.', 409);
            }
            if (function_exists('disk_free_space') && @disk_free_space($root) < 128 * 1024 * 1024) {
                throw new RuntimeException('Allow at least 128 MiB of free space before installing.', 409);
            }
            $stage = $root . '/.update-' . bin2hex(random_bytes(16));
            if (!@mkdir($stage, 0700)) throw new RuntimeException('Cannot create a private update directory.', 503);
            try {
                $signature = ReleaseDownload::fetch($tag, $stage);
                $package = UpdatePackage::stage($stage, $tag, self::trustedKeys(), $signature);
                $next = $stage . '/index.php';
                $new = file_get_contents($next);
                self::probe($next, $tag, $new);
                self::assets($stage, $package['assets']);
                return self::activate($tag, $old, $new, $package, $stage);
            } finally {
                if (realpath($stage) === $stage) {
                    foreach (new \FilesystemIterator($stage) as $file) @unlink($file->getPathname());
                    @rmdir($stage);
                }
            }
        } finally { fclose($lock); }
    }

    private static function current(string $entry): string
    {
        clearstatcache(true);
        $stat = @lstat($entry);
        if (!$stat || $stat['size'] > UpdatePackage::MAX_ENTRY || ($stat['mode'] & 0170000) !== 0100000
            || $stat['nlink'] !== 1 || realpath($entry) !== $entry || !is_readable($entry)) {
            throw new RuntimeException('Cannot safely replace the installed application.', 409);
        }
        $old = file_get_contents($entry);
        if (!is_string($old) || !str_contains(substr($old, 0, 512), "const FM_ENTRY_HASH='" . FM_ENTRY_HASH . "'")) {
            throw new RuntimeException('Application changed. Reload before updating.', 409);
        }
        UpdatePackage::identity($old, FM_RELEASE_TAG, self::trustedKeys());
        return $old;
    }

    /** Check the full destination set before adding even one file. link() never replaces a name. */
    private static function assets(string $stage, array $assets): void
    {
        $missing = [];
        foreach ($assets as $name => $hash) {
            $path = FM_PUBLIC . '/' . $name;
            $dir = dirname($path);
            if (realpath($dir) !== $dir || !is_dir($dir)) throw new RuntimeException('Unsafe application asset directory.', 409);
            if (!@lstat($path)) $missing[$path] = $stage . '/' . basename($name);
            elseif (!UpdatePackage::matches($path, $hash)) throw new RuntimeException('Asset conflict. No existing file was replaced.', 409);
        }
        foreach ($missing as $path => $source) {
            clearstatcache(true);
            if (realpath(dirname($path)) !== dirname($path) || !chmod($source, 0644) || !@link($source, $path) || !unlink($source)) {
                throw new RuntimeException('Could not safely add the new application assets.', 409);
            }
        }
    }

    private static function activate(string $tag, string $old, string $new, array $package, string $stage): array
    {
        $entry = FM_PUBLIC . '/index.php';
        $next = $stage . '/index.php';
        $before = hash('sha256', $old);
        $after = $package['entry'];
        $backup = 'app-backup-' . bin2hex(random_bytes(16));
        $mode = fileperms($entry) & 0777;
        if (fileowner($entry) !== fileowner($next) || filegroup($entry) !== filegroup($next)) {
            throw new RuntimeException('The update would change application file ownership. Upgrade manually.', 409);
        }
        if (!chmod($next, $mode) || !UpdatePackage::matches($next, $after) || !UpdatePackage::matches($entry, $before)) {
            throw new RuntimeException('Application changed during preparation. Reload before updating.', 409);
        }
        // Reserve a second copy for rollback so recovery needs no new disk allocation.
        self::save($backup . '.bak', $old);
        $base = State::directory() . '/' . $backup;
        if (!UpdatePackage::matches($base . '.bak', $before)) throw new RuntimeException('Backup verification failed.', 503);
        self::save($backup . '.restore', $old);
        if (!chmod($base . '.restore', $mode) || !UpdatePackage::matches($base . '.restore', $before)) {
            throw new RuntimeException('Cannot prepare automatic rollback.', 503);
        }
        self::save(self::journal(), json_encode(compact('backup','before','after'), JSON_THROW_ON_ERROR));
        try {
            if (!UpdatePackage::matches($entry, $before) || !@rename($next, $entry)) {
                throw new RuntimeException('Cannot activate the signed update.', 503);
            }
            self::invalidate($entry);
            if (!UpdatePackage::matches($entry, $after)) throw new RuntimeException('Activation verification failed.', 503);
            self::probe($entry, $tag, $new);
            foreach ($package['assets'] as $name => $hash) {
                if (!UpdatePackage::matches(FM_PUBLIC . '/' . $name, $hash)) throw new RuntimeException('Asset verification failed.', 503);
            }
            if (!@unlink(State::directory() . '/' . self::journal())) throw new RuntimeException('Cannot commit update.', 503);
        } catch (Throwable $error) {
            self::rollback();
            throw new RuntimeException('Update failed. The previous version is active.', 503, $error);
        }
        @unlink($base . '.restore');
        return ['installed'=>$tag, 'backup'=>$backup . '.bak'];
    }

    private static function save(string $name, string $data): void
    {
        StorageManager::writePrivate($name, $data, false);
        $file = @fopen(State::directory() . '/' . $name, 'r+b');
        if (!$file || !fsync($file)) throw new RuntimeException('Cannot persist the rollback files.', 503);
        fclose($file);
    }

    /** Idempotent even if PHP stopped between rename and clearing the journal. */
    private static function rollback(): void
    {
        $data = StorageManager::readPrivate(self::journal(), 1024);
        if ($data === null) return;
        $journal = json_decode($data, true);
        $backup = $journal['backup'] ?? '';
        $before = $journal['before'] ?? '';
        $after = $journal['after'] ?? '';
        $error = new RuntimeException('Automatic recovery stopped. Restore the private application backup manually.', 503);
        if (!is_string($backup) || !preg_match('/^app-backup-[a-f0-9]{32}$/D', $backup)
            || !is_string($before) || !is_string($after) || strlen($before) !== 64 || strlen($after) !== 64) throw $error;
        $entry = FM_PUBLIC . '/index.php';
        $restore = State::directory() . '/' . $backup . '.restore';
        if (UpdatePackage::matches($entry, $after)) {
            if (!UpdatePackage::matches($restore, $before) || !@rename($restore, $entry)) throw $error;
        }
        if (!UpdatePackage::matches($entry, $before)) throw $error;
        self::invalidate($entry);
        if (!@unlink(State::directory() . '/' . self::journal())) throw $error;
        if (UpdatePackage::matches($restore, $before)) @unlink($restore);
    }

    private static function invalidate(string $entry): void
    {
        clearstatcache(true);
        if (ini_get('opcache.enable') && function_exists('opcache_invalidate')
            && (!function_exists('opcache_is_script_cached') || @opcache_is_script_cached($entry))
            && !@opcache_invalidate($entry, true)) throw new RuntimeException('Cannot refresh the PHP code cache.', 503);
    }

    /** Run only authenticated release code, without php.ini, session startup or database migrations. */
    private static function probe(string $entry, string $tag, string $program): void
    {
        $process = @proc_open([self::cli(), '-n', $entry, '--probe-update'], [
            ['file','/dev/null','r'], ['pipe','w'], ['file','/dev/null','w'],
        ], $pipes, dirname($entry), []);
        if (!$process) throw new RuntimeException('Cannot start the PHP update probe.', 503);
        $end = microtime(true) + 5;
        while (($info = proc_get_status($process))['running'] && microtime(true) < $end) usleep(20000);
        if ($info['running']) proc_terminate($process, 9);
        $output = stream_get_contents($pipes[1], 512);
        fclose($pipes[1]);
        proc_close($process);
        if ($info['exitcode'] !== 0 || !preg_match("/const FM_ENTRY_HASH='([a-f0-9]{64})'/", substr($program, 0, 512), $match)
            || $output !== PHP_VERSION_ID . ':' . $tag . ':' . $match[1]) {
            throw new RuntimeException('The signed release failed its PHP startup check.', 409);
        }
    }
}
