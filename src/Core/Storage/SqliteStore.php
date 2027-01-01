<?php
declare(strict_types=1);

namespace FileMagician\Core\Storage;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Throwable;

/** Private SQLite files share permission checks, transactional initialization and savepoints. */
abstract class SqliteStore
{
    private int $depth = 0;
    protected readonly PDO $pdo;

    protected function __construct(private readonly string $directory)
    {
        $dir = $directory;
        if (!extension_loaded('pdo_sqlite')) {
            throw new RuntimeException('Enable PHP PDO SQLite for database storage.', 503);
        }
        $mask = umask(0077);
        try {
            if ((!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir))
                || realpath($dir) !== $dir || (fileperms($dir) & 0077)) {
                throw new RuntimeException('Check private storage permissions.', 503);
            }
            $path = $dir . '/' . static::FILE;
            self::checkFiles($path);
            $this->pdo = new PDO('sqlite:' . $path, options:[
                PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT=>5,
            ]);
            $this->pdo->exec('PRAGMA foreign_keys=ON; PRAGMA trusted_schema=OFF; PRAGMA secure_delete=ON');
            $version = (int)$this->value('PRAGMA user_version');
            if ($version < static::VERSION) {
                $this->transaction(function () {
                    $current = (int)$this->value('PRAGMA user_version');
                    if ($current < static::VERSION) {
                        $this->initialize($current);
                        $this->pdo->exec('PRAGMA user_version=' . static::VERSION);
                    }
                });
            }
            if ((int)$this->value('PRAGMA user_version') !== static::VERSION) {
                throw new RuntimeException('Unsupported SQLite schema version.', 503);
            }
        } catch (PDOException $error) {
            throw new RuntimeException('Could not open the private database.', 503, $error);
        } finally {
            umask($mask);
        }
    }

    public static function checkFiles(string $path): void
    {
        foreach (['','-journal','-wal','-shm'] as $suffix) {
            $file = $path . $suffix;
            clearstatcache(true, $file);
            $stat = @lstat($file);
            // macOS may report zero links as a concurrent commit unlinks its journal.
            if ($suffix !== '' && $stat && $stat['nlink'] === 0) {
                clearstatcache(true, $file);
                $stat = @lstat($file);
            }
            if ($stat && (($stat['mode'] & 0170000) !== 0100000 || ($stat['mode'] & 0077) || $stat['nlink'] !== 1)) {
                throw new RuntimeException('Unsafe private database or journal.', 503);
            }
        }
    }

    abstract protected function initialize(int $version): void;

    /** Reserve the writer before checking limits or versions. Nested operations can roll back independently. */
    public function transaction(callable $operation, bool $write = true): mixed
    {
        $level = $this->depth;
        $start = $level ? "SAVEPOINT nested_$level" : ($write ? 'BEGIN IMMEDIATE' : 'BEGIN');
        try {
            $this->pdo->exec($start);
            ++$this->depth;
            try {
                $result = $operation();
                $this->pdo->exec($level ? "RELEASE nested_$level" : 'COMMIT');
                return $result;
            } catch (Throwable $error) {
                $this->pdo->exec($level ? "ROLLBACK TO nested_$level; RELEASE nested_$level" : 'ROLLBACK');
                throw $error;
            } finally {
                --$this->depth;
            }
        } catch (PDOException $error) {
            throw new RuntimeException('Database transaction failed. Please retry.', 503, $error);
        }
    }

    public function run(string $sql, array $params = []): PDOStatement
    {
        try {
            $query = $this->pdo->prepare($sql);
            $query->execute($params);
            return $query;
        } catch (PDOException $error) {
            throw new RuntimeException('Private database unavailable. Check permissions and capacity.', 503, $error);
        }
    }

    public function value(string $sql, array $values = []): mixed
    {
        return $this->run($sql, $values)->fetchColumn();
    }

    public function bytes(): int
    {
        return (int)$this->value('PRAGMA page_count') * (int)$this->value('PRAGMA page_size');
    }

    public function check(): void
    {
        if ($this->value('PRAGMA integrity_check') !== 'ok' || $this->run('PRAGMA foreign_key_check')->fetch()) {
            throw new RuntimeException('Integrity check failed. Check your private backups.', 503);
        }
    }

    public function compact(): void
    {
        $this->run('VACUUM');
    }

    public function backup(): string
    {
        $name = 'backup-' . basename(static::FILE, '.sqlite') . '-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.sqlite';
        $path = $this->directory . '/' . $name;
        $mask = umask(0077);
        try {
            $this->run('VACUUM INTO ?', [$path]);
            return $path;
        } finally {
            umask($mask);
        }
    }
}
