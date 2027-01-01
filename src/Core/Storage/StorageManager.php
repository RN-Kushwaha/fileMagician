<?php
declare(strict_types=1);

namespace FileMagician\Core\Storage;

use RuntimeException;

/** A private, non-secret marker pins the authority independently of database health. */
final class StorageManager
{
    private const MARKER = 'storage-mode';
    private static ?string $mode = null;

    public static function selected(): ?string
    {
        if (self::$mode !== null) return self::$mode;
        $path = State::directory() . '/' . self::MARKER;
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) return null;
        $mode = self::readPrivate(self::MARKER, 32);
        if (!in_array($mode, ['sqlite','files','configured-sqlite','configured-files'],true)) {
            throw new RuntimeException('Invalid private storage mode.', 503);
        }
        return self::$mode = $mode;
    }

    public static function sqliteRequired(): bool
    {
        return in_array(self::selected(), ['sqlite','configured-sqlite'],true);
    }

    public static function requireSystem(): Database
    {
        $db = Database::connection();
        if (!$db) throw new RuntimeException('Restore the configured SQLite storage.', 503);
        return $db;
    }

    /** Check before reading saved policies, including when credentials come from the server. */
    public static function verify(): void
    {
        if (self::sqliteRequired()) {
            self::requireSystem();
        } elseif (self::selected() === null && is_file(State::directory() . '/' . Database::FILE)
            && Database::connection()?->value("SELECT 1 FROM settings WHERE name='storage.mode'")) {
            throw new RuntimeException('Restore the private storage marker.', 503);
        }
    }

    /** Existing private settings stay in their original store. */
    public static function backend(): string
    {
        if (self::selected() !== null) return self::sqliteRequired() ? 'sqlite' : 'files';
        $dir = State::directory();
        foreach (['account.json','projects.json','workspace.json','settings.json','workspace.txt','login.json','recovery-attempts.json'] as $name) {
            if (file_exists($dir . '/' . $name) || is_link($dir . '/' . $name)) return 'files';
        }
        return Database::connection() ? 'sqlite' : 'files';
    }

    /** Called under the setup lock, before writing the initial workspace and account. */
    public static function forSetup(): string
    {
        if (self::selected() !== null) throw new RuntimeException('Account already configured.', 409);
        if (self::backend() === 'sqlite') {
            try {
                $system = self::requireSystem();
                $users = Database::open()?->users();
                if ($users) {
                    $system->transaction(static fn() => $system->run("DELETE FROM settings WHERE 0"));
                    $users->transaction(static fn() => $users->run("DELETE FROM accounts WHERE 0"));
                    return 'sqlite';
                }
            } catch (RuntimeException) {
                // Only an unconfigured installation is allowed to choose the file backend.
            }
        }
        return 'files';
    }

    public static function pin(string $mode): void
    {
        if (self::selected() === $mode) return;
        $lock = State::lock('storage.lock');
        try {
            if (self::selected() === $mode) return;
            if (self::selected() !== null) throw new RuntimeException('Storage mode is already set.', 409);
            if (in_array($mode, ['sqlite','configured-sqlite'], true)) {
                self::requireSystem()->run("INSERT INTO settings(name,value) VALUES('storage.mode',?)", [$mode]);
            }
            self::writePrivate(self::MARKER, $mode, false);
            self::$mode = $mode;
        } finally {
            fclose($lock);
        }
    }

    /** Settings saved before local setup may belong to an externally managed account. */
    public static function pinSettings(): void
    {
        if (self::selected() !== null) return;
        self::pin(is_file(State::directory() . '/account.json') ? 'files' : 'configured-' . self::backend());
    }

    public static function readPrivate(string $name, int $limit): ?string
    {
        if ($name !== basename($name)) throw new RuntimeException('Invalid private filename.', 503);
        $path = State::directory() . '/' . $name;
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (!$stat) return null;
        if (($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1 || $stat['size'] > $limit) {
            throw new RuntimeException('Unsafe private storage file.',503);
        }
        $data = file_get_contents($path,false,null,0,$limit+1);
        if ($data === false || strlen($data) > $limit) throw new RuntimeException('Cannot read private storage.',503);
        return $data;
    }

    public static function writePrivate(string $name, #[\SensitiveParameter] string $data, bool $replace = true): void
    {
        $dir = State::directory();
        if ($name !== basename($name)) throw new RuntimeException('Invalid private filename.', 503);
        $path = $dir . '/' . $name;
        $stage = $dir . '/.fm-private-' . bin2hex(random_bytes(16));
        $handle = @fopen($stage,'xb');
        if (!$handle) throw new RuntimeException('Cannot create private storage.',503);
        try {
            if (!chmod($stage,0600) || fwrite($handle,$data) !== strlen($data) || !fflush($handle)
                || is_link($path) || !($replace ? rename($stage,$path) : @link($stage,$path))) {
                throw new RuntimeException('Cannot save private storage.',503);
            }
        } finally {
            fclose($handle);
            if (is_file($stage)) unlink($stage);
        }
    }
}
