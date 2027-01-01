<?php
declare(strict_types=1);

namespace FileMagician\Core\Storage;

use FileMagician\Core\Configuration\Config;
use RuntimeException;
use Throwable;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    http_response_code(404);
    exit;
}

/** Optional private SQLite store. File access and recovery also work on hosts without PDO. */
final class Database extends SqliteStore
{
    public const VERSION = 4;
    public const REMEMBER_LIFETIME = 86400;
    public const IDLE_LIFETIME = 3600;
    public const SESSION_LIFETIME = 28800;
    public const SESSION_VALID = 'CASE WHEN remembered=1 THEN started>?-' . self::REMEMBER_LIFETIME
        . ' ELSE seen>?-' . self::IDLE_LIFETIME . ' AND started>?-' . self::SESSION_LIFETIME . ' END';
    public const FILE = 'system.sqlite';
    private ?UserDatabase $users = null;
    private bool $checkedUsers = false;
    public readonly string $scope;

    /** Settings are needed to resolve the workspace, before a scope can be bound. */
    public static function connection(): ?self
    {
        static $db, $checked = false;
        if (!$checked) {
            $checked = true;
            if (extension_loaded('pdo_sqlite') && Config::get('FM_SQLITE') !== '0') {
                try {
                    if (StorageManager::sqliteRequired() && !is_file(State::directory() . '/' . self::FILE)) {
                        throw new RuntimeException('Missing system database.');
                    }
                    $instance = new self();
                    if (StorageManager::sqliteRequired() && $instance->value("SELECT value FROM settings WHERE name='storage.mode'") !== StorageManager::selected()) {
                        throw new RuntimeException('Wrong system database.');
                    }
                    $db = $instance;
                } catch (Throwable $error) {
                    error_log('fileMagician SQLite unavailable: ' . $error->getMessage());
                }
            }
        }
        return $db;
    }

    public static function open(): ?self
    {
        $db = self::connection();
        if (!$db || isset($db->scope)) return $db;
        $state = State::directory();
        $root = realpath(State::workspace()) ?: State::workspace();
        if (str_starts_with($state . '/', $root . '/') || str_starts_with($root . '/', $state . '/')) {
            return null;
        }
        $db->scope = hash('sha256', $root);
        return $db;
    }

    private function __construct()
    {
        parent::__construct(State::directory());
        if ((int)$this->value('SELECT max(version) FROM schema_migrations') !== self::VERSION
            || (int)$this->value("SELECT count(*) FROM sqlite_master WHERE type='table'
                AND name IN ('settings','sessions','activity_logs')") !== 3) {
            throw new RuntimeException('Incomplete system database.', 503);
        }
    }

    public function users(): ?UserDatabase
    {
        // User storage failure must not invalidate or bypass system session checks.
        if (!$this->checkedUsers) {
            $this->checkedUsers = true;
            try {
                if (StorageManager::selected() === 'sqlite' && !is_file(State::directory() . '/' . UserDatabase::FILE)) {
                    throw new RuntimeException('Missing account database.');
                }
                $this->users = new UserDatabase($this->scope);
            } catch (Throwable $error) {
                error_log('User database unavailable: ' . $error->getMessage());
            }
        }
        return $this->users;
    }

    protected function initialize(int $version): void
    {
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
            ");
            $this->run('INSERT INTO schema_migrations VALUES(1,?)', [time()]);
        }
        if ($version < 2) {
            $this->pdo->exec('ALTER TABLE sessions ADD COLUMN remembered INTEGER NOT NULL DEFAULT 0');
            $this->run('INSERT INTO schema_migrations VALUES(2,?)', [time()]);
        }
        if ($version < 3) {
            $this->pdo->exec('CREATE INDEX activity_errors ON activity_logs(scope,id) WHERE status>=400');
            $this->run('INSERT INTO schema_migrations VALUES(3,?)', [time()]);
        }
        if ($version < 4) {
            $this->pdo->exec('CREATE INDEX activity_time ON activity_logs(scope,at,id)');
            $this->run('INSERT INTO schema_migrations VALUES(4,?)', [time()]);
        }
    }

    public function retention(string $category = 'retention'): int
    {
        return (int)($this->value('SELECT value FROM settings WHERE name=?', [$category]) ?: ($category === 'loginDays' ? 90 : 30));
    }

    public function prune(): int
    {
        return $this->transaction(function () {
            $now = time();
            $logs = $now - $this->retention() * 86400;
            $errors = $now - $this->retention('errorDays') * 86400;
            $security = $now - $this->retention('loginDays') * 86400;
            $deleted = $this->run("DELETE FROM activity_logs WHERE at < ? AND at < CASE
                WHEN action IN ('login','logout','revoke','account','setup','denied') THEN ?
                WHEN status>=400 THEN ? ELSE ? END", [max($logs,$errors,$security),$security,$errors,$logs])->rowCount();
            $deleted += $this->run('DELETE FROM activity_logs WHERE id <= (SELECT id FROM activity_logs ORDER BY id DESC LIMIT 1 OFFSET 50000)')->rowCount();
            $deleted += $this->run('DELETE FROM sessions WHERE NOT (' . self::SESSION_VALID . ')', [$now, $now, $now])->rowCount();
            $this->run("INSERT OR REPLACE INTO settings VALUES('lastCleanup',?)", [$now]);
            return $deleted;
        });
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
}
