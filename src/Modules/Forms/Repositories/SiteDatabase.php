<?php
declare(strict_types=1);

namespace FileMagician\Modules\Forms\Repositories;

use FileMagician\Core\Storage\SqliteStore;

/** One private SQLite connection per deployment, shared by nested mail and form operations. */
final class SiteDatabase extends SqliteStore
{
    public const FILE = 'mail.sqlite';
    private const TABLES = ['settings','templates','mail_threads','mail_jobs','mail_content','intake',
        'subscribers','subscription_links','signup_policies','suppressions','campaigns'];
    public const VERSION = 1;

    public static function open(string $dir): self
    {
        // Keep a transaction on the same connection even when a service calls another repository.
        static $sites = [];
        if (isset($sites[$dir]) && ($site = $sites[$dir]->get())) return $site;
        $site = new self($dir);
        $sites[$dir] = \WeakReference::create($site);
        return $site;
    }

    protected function initialize(int $version): void
    {
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE entries (id TEXT PRIMARY KEY, payload TEXT NOT NULL, read INTEGER NOT NULL DEFAULT 0 CHECK(read IN (0,1)));
            CREATE INDEX unread_entries ON entries(id) WHERE read=0;
            CREATE TABLE submission_limits (id TEXT PRIMARY KEY, sender TEXT NOT NULL, expires INTEGER NOT NULL);
            CREATE TABLE reply_limits (recipient TEXT PRIMARY KEY, claim TEXT NOT NULL, expires INTEGER NOT NULL);
            CREATE TABLE intake (id TEXT PRIMARY KEY REFERENCES entries(id) ON DELETE CASCADE, payload TEXT NOT NULL);
            CREATE TABLE settings (id TEXT PRIMARY KEY, payload TEXT NOT NULL);
            CREATE TABLE templates (id TEXT PRIMARY KEY, payload TEXT NOT NULL);
            CREATE TABLE template_versions (template_id TEXT NOT NULL REFERENCES templates(id) ON DELETE CASCADE,
                version INTEGER NOT NULL, saved INTEGER NOT NULL, payload TEXT NOT NULL, PRIMARY KEY(template_id,version));
            CREATE TABLE mail_threads (id TEXT PRIMARY KEY, payload TEXT NOT NULL);
            CREATE TRIGGER delete_conversation AFTER DELETE ON entries BEGIN
                DELETE FROM mail_threads WHERE id=OLD.id;
            END;
            CREATE TABLE mail_jobs (id TEXT PRIMARY KEY, state TEXT NOT NULL, created INTEGER NOT NULL, next INTEGER NOT NULL, payload TEXT NOT NULL);
            CREATE INDEX delivery_order ON mail_jobs(state,next,created);
            CREATE TABLE mail_content (id TEXT PRIMARY KEY REFERENCES mail_jobs(id) ON DELETE CASCADE, payload TEXT NOT NULL);
            CREATE TABLE campaigns (id TEXT PRIMARY KEY, payload TEXT NOT NULL);
            CREATE TABLE subscribers (id TEXT PRIMARY KEY, email TEXT NOT NULL COLLATE NOCASE, payload TEXT NOT NULL);
            CREATE INDEX subscriber_email ON subscribers(email);
            CREATE TABLE subscription_links (id TEXT PRIMARY KEY, payload TEXT NOT NULL);
            CREATE TABLE signup_policies (id TEXT PRIMARY KEY, payload TEXT NOT NULL);
            CREATE TABLE suppressions (id TEXT PRIMARY KEY, payload TEXT NOT NULL);
            SQL);
    }

    public function supportsJson(): bool
    {
        // Older SQLite builds can omit JSON1. Keep the streaming PHP path available there.
        try {
            return (bool)$this->pdo->query("SELECT json_valid('{}')")->fetchColumn();
        } catch (\PDOException $error) {
            if (str_contains($error->getMessage(), 'no such function')) return false;
            throw $error;
        }
    }

    private static function checkTable(string $table): void
    {
        if (!in_array($table, self::TABLES, true)) throw new \InvalidArgumentException('Unknown mail table.');
    }

    public function get(string $table, string $id): ?array
    {
        self::checkTable($table);
        $payload = $this->run("SELECT payload FROM $table WHERE id=?", [$id])->fetchColumn();
        return $payload === false ? null : json_decode($payload, true, 24, JSON_THROW_ON_ERROR);
    }

    public function has(string $table, string $id): bool
    {
        self::checkTable($table);
        return (bool)$this->run("SELECT 1 FROM $table WHERE id=?", [$id])->fetchColumn();
    }

    public function count(string $table): int
    {
        self::checkTable($table);
        return (int)$this->run("SELECT count(*) FROM $table")->fetchColumn();
    }

    public function put(string $table, string $id, array $record): void
    {
        self::checkTable($table);
        $payload = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if ($table === 'mail_jobs') {
            $this->run('INSERT INTO mail_jobs(id,state,created,next,payload) VALUES (?,?,?,?,?)
                ON CONFLICT(id) DO UPDATE SET state=excluded.state,created=excluded.created,next=excluded.next,payload=excluded.payload',
                [$id,$record['state'],$record['created'],$record['next'],$payload]);
        } elseif ($table === 'subscribers') {
            $this->run('INSERT INTO subscribers(id,email,payload) VALUES (?,?,?)
                ON CONFLICT(id) DO UPDATE SET email=excluded.email,payload=excluded.payload', [$id,$record['email'],$payload]);
        } else {
            $this->run("INSERT INTO $table(id,payload) VALUES (?,?) ON CONFLICT(id) DO UPDATE SET payload=excluded.payload", [$id,$payload]);
        }
    }

    public function remove(string $table, string $id): bool
    {
        self::checkTable($table);
        return $this->run("DELETE FROM $table WHERE id=?", [$id])->rowCount() > 0;
    }

    /** Stream bounded collections without loading message bodies or past template versions. */
    public function records(string $table): iterable
    {
        self::checkTable($table);
        foreach ($this->run("SELECT id,payload FROM $table ORDER BY id") as $row) {
            yield $row['id'] => json_decode($row['payload'], true, 24, JSON_THROW_ON_ERROR);
        }
    }
}
