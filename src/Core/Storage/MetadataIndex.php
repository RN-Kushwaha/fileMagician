<?php
declare(strict_types=1);

namespace FileMagician\Core\Storage;

use FileMagician\Core\Configuration\Config;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Disposable, read-side metadata. One nonblocking writer per slot, no locks on
 * manager databases. Only callers walking current, authorized paths may look up a row.
 */
final class MetadataIndex
{
    private const LIMIT = 10000;
    private array $previous = [];
    private array $added = [];
    private int $started;
    private int $visited = 0;
    private PDO $db;

    private function __construct(private string $scope, private $lock)
    {
        $this->started = time();
    }

    public static function open(string $root, string $purpose): ?self
    {
        if (Config::get('FM_METADATA_INDEX') !== '1' || Config::get('FM_SQLITE') === '0'
            || !extension_loaded('pdo_sqlite')) return null;
        $scope = hash('sha256', "1\0$root\0$purpose");
        // Direct mapping bounds retention across projects and search terms.
        $family = match (true) {
            str_starts_with($purpose, "search\0") => 'search',
            str_starts_with($purpose, 'status-') => 'status',
            default => 'usage',
        };
        $slot = 'metadata-' . $family . '-' . (hexdec($scope[0]) % 4);
        try {
            $lock = State::lock("$slot.lock", wait:false);
            if (!$lock) return null;
            $file = State::directory() . "/$slot.sqlite";
            SqliteStore::checkFiles($file);
            $index = new self($scope, $lock);
            try {
                $index->load($file);
            } catch (PDOException $error) {
                // SQLITE_CORRUPT / SQLITE_NOTADB. Never remove a busy or inaccessible store.
                if (!in_array($error->errorInfo[1] ?? null, [11,26], true)) return null;
                unset($index->db);
                if (!@unlink($file)) return null;
                $index->load($file);
            }
            return $index;
        } catch (RuntimeException) {
            return null;
        }
    }

    private function load(string $file): void
    {
        $this->previous = [];
        $mask = umask(0077);
        try {
            $this->db = new PDO("sqlite:$file", options:[PDO::ATTR_TIMEOUT=>0]);
        } finally {
            umask($mask);
        }
        $this->db->exec('PRAGMA trusted_schema=OFF');
        $this->db->exec('PRAGMA max_page_count=1024');
        $this->db->exec('CREATE TABLE IF NOT EXISTS entries (id TEXT PRIMARY KEY, value TEXT NOT NULL) WITHOUT ROWID');
        $rows = $this->db->query('SELECT id,substr(value,1,193) FROM entries WHERE length(id)=44 LIMIT 10001');
        while ($row = $rows->fetch(PDO::FETCH_NUM)) {
            if (count($this->previous) >= self::LIMIT) throw new RuntimeException('Invalid metadata cache.');
            $this->previous[$row[0]] = (string)$row[1];
        }
    }

    public static function fingerprint(string $id, array $stat, int $started): ?string
    {
        // Same-second rewrites can preserve all observable stat fields.
        if (max($stat['ctime'], $stat['mtime']) >= $started) return null;
        return base64_encode(hash('sha256', pack('J6', $stat['dev'], $stat['ino'], $stat['size'],
            $stat['ctime'], $stat['mtime'], $stat['mode']) . $id, true));
    }

    public function lookup(string $id, array $stat, callable $scan): ?array
    {
        $key = self::fingerprint($this->scope . $id, $stat, $this->started);
        if ($key === null || ++$this->visited > self::LIMIT) return $scan();
        $record = $this->previous[$key] ?? null;
        if ($record !== null) {
            $json = substr($record, 64);
            if (hash('sha256', $key . $json) === substr($record, 0, 64)) {
                $value = json_decode($json, true, 3);
                if (is_array($value)) {
                    unset($this->previous[$key]);
                    return $value;
                }
            }
        }
        $value = $scan();
        if ($value !== null) {
            $json = json_encode($value, JSON_THROW_ON_ERROR);
            $this->added[$key] = hash('sha256', $key . $json) . $json;
        }
        return $value;
    }

    /** Release the slot even when an exception trace still references the scan arguments. */
    public function close(): void
    {
        unset($this->db);
        if (is_resource($this->lock)) fclose($this->lock);
    }

    public function save(): void
    {
        if (!$this->previous && !$this->added) return;
        try {
            $this->db->beginTransaction();
            $delete = $this->db->prepare('DELETE FROM entries WHERE id=?');
            foreach ($this->previous as $key => $_) $delete->execute([$key]);
            $insert = $this->db->prepare('INSERT INTO entries VALUES(?,?)');
            foreach ($this->added as $key => $value) $insert->execute([$key,$value]);
            $this->db->commit();
        } catch (PDOException) {
            // Dropping this connection rolls back an incomplete refresh.
            unset($this->db);
        }
    }
}
