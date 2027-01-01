<?php
declare(strict_types=1);

namespace FileMagician\Core\Storage;

use PDO;
use RuntimeException;

/** Preferences belong to the installation account. File lists and recovery indexes are workspace scoped. */
final class UserDatabase extends SqliteStore
{
    public const FILE = 'users.sqlite';
    public const VERSION = 3;

    public function __construct(public readonly string $scope)
    {
        parent::__construct(State::directory());
        if ((int)$this->value("SELECT count(*) FROM sqlite_master WHERE type='table'
            AND name IN ('settings','history','bookmarks','recent_files','accounts')") !== 5) {
            throw new RuntimeException('Incomplete user database.', 503);
        }
    }

    protected function initialize(int $version): void
    {
        if ($version === 0) $this->pdo->exec(<<<'SQL'
            CREATE TABLE settings(name TEXT PRIMARY KEY, value TEXT NOT NULL);
            CREATE TABLE history(scope TEXT NOT NULL, id TEXT NOT NULL, path TEXT NOT NULL,
                action TEXT NOT NULL CHECK(action IN ('save','delete')), at INTEGER NOT NULL,
                PRIMARY KEY(scope,id));
            CREATE VIEW file_versions AS SELECT * FROM history WHERE action='save';
            CREATE VIEW trash AS SELECT * FROM history WHERE action='delete';
            CREATE TABLE bookmarks(scope TEXT NOT NULL, path TEXT NOT NULL, at INTEGER NOT NULL, PRIMARY KEY(scope,path));
            CREATE TABLE recent_files(scope TEXT NOT NULL, path TEXT NOT NULL, at INTEGER NOT NULL, PRIMARY KEY(scope,path));
            CREATE INDEX recent_age ON recent_files(at);
            SQL);
        if ($version < 2) $this->pdo->exec('CREATE TABLE accounts (id INTEGER PRIMARY KEY CHECK(id=1),
            email TEXT NOT NULL, password_hash TEXT NOT NULL, backup_codes TEXT NOT NULL)');
        if ($version < 3) {
            $this->pdo->exec('CREATE INDEX history_time ON history(scope,at,id);
                DROP INDEX IF EXISTS history_lookup;
                CREATE INDEX history_lookup ON history(scope,action,at,id)');
        }
    }

    public function recentDays(): int
    {
        return (int)$this->value("SELECT value FROM settings WHERE name='recentDays'");
    }

    public function prune(): int
    {
        return $this->transaction(function () {
            $days = $this->recentDays();
            $removed = $days ? $this->run('DELETE FROM recent_files WHERE at<?', [time()-86400*$days])->rowCount() : 0;
            $this->run("INSERT OR REPLACE INTO settings VALUES('lastCleanup',?)", [time()]);
            return $removed;
        });
    }

    /** Clear a removed staging workspace's indexes. Activity retains its normal audit lifetime. */
    public function forgetWorkspace(string $root): void
    {
        $scope = hash('sha256', $root);
        if ($scope === $this->scope) throw new RuntimeException('Cannot remove the active workspace index.', 409);
        $this->transaction(function () use ($scope) {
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
}
