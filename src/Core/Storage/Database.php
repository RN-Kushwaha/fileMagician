<?php
declare(strict_types=1);

namespace FileMagician\Core\Storage;

use FileMagician\Core\Configuration\Config;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    http_response_code(404);
    exit;
}

/** Optional private SQLite store. File access and recovery also work on hosts without PDO. */
final class Database
{
    public const VERSION = 3;
    public const REMEMBER_LIFETIME = 86400;
    public const IDLE_LIFETIME = 3600;
    public const SESSION_LIFETIME = 28800;
    public const SESSION_VALID = 'CASE WHEN remembered=1 THEN started>?-' . self::REMEMBER_LIFETIME
        . ' ELSE seen>?-' . self::IDLE_LIFETIME . ' AND started>?-' . self::SESSION_LIFETIME . ' END';
    private PDO $pdo;
    public readonly string $scope;

    public static function open(): ?self
    {
        static $db, $checked = false;
        if (!$checked) {
            $checked = true;
            if (extension_loaded('pdo_sqlite') && Config::get('FM_SQLITE') !== '0') {
                try {
                    $db = new self();
                } catch (Throwable $error) {
                    error_log('fileMagician SQLite unavailable: ' . $error->getMessage());
                }
            }
        }
        return $db;
    }

    private function __construct()
    {
        $state = State::directory();
        $root = realpath(State::workspace()) ?: State::workspace();
        if (str_starts_with($state . '/', $root . '/') || str_starts_with($root . '/', $state . '/')) {
            throw new RuntimeException('Separate workspace and private state.');
        }
        $this->scope = hash('sha256', $root);
        $file = $state . '/database.sqlite';
        if (is_link($file) || (file_exists($file) && (!is_file($file) || !is_writable($file)))) {
            throw new RuntimeException('Invalid or unwritable database path.');
        }
        $mask = umask(0077);
        try {
            $this->pdo = new PDO('sqlite:' . $file, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 5,
            ]);
            $this->pdo->exec('PRAGMA foreign_keys=ON; PRAGMA trusted_schema=OFF');
            $version = (int)$this->value('PRAGMA user_version');
            if ($version > self::VERSION) throw new RuntimeException('Incompatible database schema.');
            if ($version < self::VERSION) $this->migrate();
            // Reject a partial schema before attaching sessions to this database.
            if ((int)$this->value('SELECT max(version) FROM schema_migrations') !== self::VERSION
                || (int)$this->value("SELECT count(*) FROM sqlite_master WHERE type='table'
                    AND name IN ('settings','sessions','activity_logs','history','bookmarks','recent_files')") !== 6) {
                throw new RuntimeException('Incomplete database schema.');
            }
        } finally {
            umask($mask);
        }
    }

    public function run(string $sql, array $values = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($values);
        return $statement;
    }

    public function value(string $sql, array $values = []): mixed
    {
        return $this->run($sql, $values)->fetchColumn();
    }

    public function write(callable $work): mixed
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $this->pdo->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    private function migrate(): void
    {
        $this->write(function () {
            $version = (int)$this->value('PRAGMA user_version');
            if ($version === 0) {
                $this->pdo->exec("
                    CREATE TABLE schema_migrations(version INTEGER PRIMARY KEY, applied_at INTEGER NOT NULL);
                    CREATE TABLE sessions(id INTEGER PRIMARY KEY AUTOINCREMENT, token TEXT NOT NULL UNIQUE,
                        account TEXT NOT NULL, started INTEGER NOT NULL, seen INTEGER NOT NULL, ip TEXT, device TEXT);
                    CREATE INDEX session_age ON sessions(seen);
                    CREATE TABLE settings(name TEXT PRIMARY KEY, value TEXT NOT NULL);
                    CREATE TABLE activity_logs(id INTEGER PRIMARY KEY, scope TEXT NOT NULL, at INTEGER NOT NULL,
                        action TEXT NOT NULL, path TEXT NOT NULL, target TEXT NOT NULL, status INTEGER NOT NULL,
                        ip TEXT NOT NULL, detail TEXT NOT NULL);
                    CREATE INDEX activity_scope ON activity_logs(scope, id);
                    CREATE INDEX activity_action ON activity_logs(scope, action, id);
                    CREATE INDEX activity_age ON activity_logs(at);
                    CREATE VIEW login_attempts AS SELECT * FROM activity_logs WHERE action='login';
                    CREATE VIEW error_logs AS SELECT * FROM activity_logs WHERE status >= 400;
                    CREATE TABLE history(scope TEXT NOT NULL, id TEXT NOT NULL, path TEXT NOT NULL,
                        action TEXT NOT NULL CHECK(action IN ('save','delete')), at INTEGER NOT NULL,
                        PRIMARY KEY(scope,id));
                    CREATE INDEX history_lookup ON history(scope,action,at);
                    CREATE VIEW file_versions AS SELECT * FROM history WHERE action='save';
                    CREATE VIEW trash AS SELECT * FROM history WHERE action='delete';
                    CREATE TABLE bookmarks(scope TEXT NOT NULL, path TEXT NOT NULL, at INTEGER NOT NULL, PRIMARY KEY(scope,path));
                    CREATE TABLE recent_files(scope TEXT NOT NULL, path TEXT NOT NULL, at INTEGER NOT NULL, PRIMARY KEY(scope,path));
                ");
                $this->run('INSERT INTO schema_migrations VALUES(1,?)', [time()]);
                $this->pdo->exec('PRAGMA user_version=1');
            }
            if ($version < 2) {
                $this->pdo->exec('ALTER TABLE sessions ADD COLUMN remembered INTEGER NOT NULL DEFAULT 0');
                $this->run('INSERT INTO schema_migrations VALUES(2,?)', [time()]);
                $this->pdo->exec('PRAGMA user_version=2');
            }
            if ($version < 3) {
                $this->pdo->exec('CREATE INDEX activity_errors ON activity_logs(scope,id) WHERE status>=400');
                $this->run('INSERT INTO schema_migrations VALUES(3,?)', [time()]);
                $this->pdo->exec('PRAGMA user_version=3');
            }
        });
    }

    /** Clear a removed staging workspace's indexes. Activity retains its normal audit lifetime. */
    public function forgetWorkspace(string $root): void
    {
        $scope = hash('sha256', $root);
        if ($scope === $this->scope) throw new RuntimeException('Cannot remove the active workspace index.', 409);
        $this->write(function () use ($scope) {
            $this->run('DELETE FROM history WHERE scope=?', [$scope]);
            $this->run('DELETE FROM bookmarks WHERE scope=?', [$scope]);
            $this->run('DELETE FROM recent_files WHERE scope=?', [$scope]);
            $this->run('DELETE FROM settings WHERE name=?', ['history-' . $scope]);
        });
    }

    /** Only editor controls can be persisted by the client. */
    public function preferences(): array
    {
        return $this->run("SELECT substr(name,8),value FROM settings WHERE name LIKE 'editor.%'")->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function savePreference(string $key, string $value): void
    {
        $valid = match ($key) {
            'theme' => in_array($value, ['auto','eclipse','monokai','textmate'], true),
            'font_size' => preg_match('/^(1[0-8]|20|22|25|30)px$/D', $value),
            'soft_tab_size' => preg_match('/^([1-9]|1[0-6])$/D', $value),
            'wrap_text','soft_tab','show_invisible','show_gutter','show_indent' => in_array($value,['true','false'],true),
            default => false,
        };
        if (!$valid) throw new RuntimeException('Invalid editor preference.', 400);
        $this->run('INSERT OR REPLACE INTO settings VALUES(?,?)', ['editor.' . $key, $value]);
    }

    public function retention(): int
    {
        return (int)($this->value("SELECT value FROM settings WHERE name='retention'") ?: 30);
    }

    public function prune(): void
    {
        $now = time();
        $this->run('DELETE FROM activity_logs WHERE at < ?', [$now - $this->retention() * 86400]);
        $this->run('DELETE FROM activity_logs WHERE id <= (SELECT id FROM activity_logs ORDER BY id DESC LIMIT 1 OFFSET 50000)');
        $this->run('DELETE FROM sessions WHERE NOT (' . self::SESSION_VALID . ')', [$now, $now, $now]);
    }

    /** Logging must never turn a completed filesystem operation into a reported failure. */
    public static function log(string $action, string $path = '', int $status = 200, string $target = '', string $detail = ''): void
    {
        try {
            $db = self::open();
            if (!$db) return;
            // A malformed path must not poison JSON responses for the entire log.
            if (strlen($path) > 2048 || !preg_match('//u', $path)) $path = '[invalid path]';
            $db->run('INSERT INTO activity_logs(scope,at,action,path,target,status,ip,detail) VALUES(?,?,?,?,?,?,?,?)',
                [$db->scope, time(), $action, $path, $target,
                    $status, $_SERVER['REMOTE_ADDR'] ?? 'CLI', $detail]);
            if ((int)$db->pdo->lastInsertId() % 100 === 1) $db->prune();
        } catch (Throwable $e) {
            error_log('fileMagician activity unavailable: ' . $e->getMessage());
        }
    }

    public function backup(): string
    {
        $path = State::directory() . '/backup-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->run('VACUUM INTO ?', [$path]);
        return $path;
    }
}
