<?php
declare(strict_types=1);

namespace FileMagician\Modules\Forms\Repositories;

use FilesystemIterator;
use PDO;
use RuntimeException;

// The presence of an initialized database selects SQLite for this deployment.
final class FormEntries
{
    private const ID = '/^\d{10}-[a-f0-9]{24}(?:-read)?$/D';
    private const MAX_ENTRIES = 5000;

    private ?PDO $database = null;
    private string $path;

    public function __construct(private readonly string $dir)
    {
        $this->path = $dir . '/inbox.sqlite';
        if (is_link($this->path) || is_link($this->path . '-journal')) {
            throw new RuntimeException('Unexpected link in private form storage.', 503);
        }
        if (is_file($this->path)) {
            $this->database = self::open($this->path);
        }
    }

    public static function sqliteAvailable(): bool
    {
        return class_exists(PDO::class) && in_array('sqlite', PDO::getAvailableDrivers(), true);
    }

    private static function open(string $path): PDO
    {
        if (!self::sqliteAvailable()) {
            throw new RuntimeException('This inbox uses SQLite. Ask your host to enable PDO SQLite before opening it.', 503);
        }
        $db = new PDO('sqlite:' . $path, options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA secure_delete = ON');
        $db->exec('CREATE TABLE IF NOT EXISTS entries (id TEXT PRIMARY KEY, payload TEXT NOT NULL DEFAULT \'\', read INTEGER NOT NULL DEFAULT 0)');
        return $db;
    }

    public function backend(): string
    {
        return $this->database ? 'sqlite' : 'files';
    }

    public function enableSqlite(): void
    {
        if ($this->database) return;
        if ($this->fileIds()) {
            throw new RuntimeException('Choose SQLite before the inbox receives submissions.', 409);
        }

        // The receiver and inbox share the limits lock when selecting or writing storage.
        $temp = $this->dir . '/.inbox-' . bin2hex(random_bytes(12));
        try {
            self::open($temp);
            if (!rename($temp, $this->path)) throw new RuntimeException('Cannot activate SQLite storage.', 503);
            $this->database = self::open($this->path);
        } finally {
            if (is_file($temp)) @unlink($temp);
        }
    }

    public static function reference(string $id): string
    {
        return str_ends_with($id, '-read') ? substr($id, 0, -5) : $id;
    }

    private function fileIds(): array
    {
        $ids = [];
        if (!is_dir($this->dir)) return $ids;
        foreach (new FilesystemIterator($this->dir) as $file) {
            $id = $file->getBasename('.json');
            if (!$file->isLink() && $file->isFile() && $file->getExtension() === 'json' && preg_match(self::ID, $id)) {
                $ids[] = $id;
            }
        }
        rsort($ids, SORT_STRING);
        return $ids;
    }

    public function ids(bool $unread = false): array
    {
        if ($this->database) {
            $query = "SELECT id || CASE WHEN read = 1 THEN '-read' ELSE '' END FROM entries";
            return $this->database->query($query . ($unread ? ' WHERE read = 0' : '') . ' ORDER BY id DESC')->fetchAll(PDO::FETCH_COLUMN);
        }
        return array_values(array_filter($this->fileIds(), static fn($id) => !$unread || !str_ends_with($id, '-read')));
    }

    private function fromFile(string $id): ?array
    {
        return FormStorage::read($this->dir . '/' . $id . '.json');
    }

    public function read(string $id): ?array
    {
        if (!preg_match(self::ID, $id)) return null;
        if (!$this->database) return $this->fromFile($id);
        $query = $this->database->prepare('SELECT payload FROM entries WHERE id = ? AND read = ?');
        $query->execute([self::reference($id), (int)str_ends_with($id, '-read')]);
        $text = $query->fetchColumn();
        return $text === false ? null : json_decode($text, true, 24, JSON_THROW_ON_ERROR);
    }

    public function add(string $id, array $entry): void
    {
        $count = $this->database ? (int)$this->database->query('SELECT count(*) FROM entries')->fetchColumn()
            : count($this->fileIds());
        if ($count >= self::MAX_ENTRIES) throw new RuntimeException('Inbox full.', 503);
        if ($this->database) {
            $query = $this->database->prepare('INSERT INTO entries (id,payload,read) VALUES (?,?,?)');
            $query->execute([self::reference($id), json_encode($entry, JSON_THROW_ON_ERROR), (int)str_ends_with($id, '-read')]);
        } else {
            FormStorage::save($this->dir . '/' . $id . '.json', $entry);
        }
    }

    public function change(string $id, string $action): void
    {
        if (!in_array($action, ['read','unread','delete'], true) || !preg_match(self::ID, $id)) {
            throw new RuntimeException('Invalid submission or action.', 400);
        }
        if (!$this->read($id)) throw new RuntimeException('Submission changed. Refresh the inbox.', 409);
        $reference = self::reference($id);
        if ($this->database) {
            $query = $this->database->prepare($action === 'delete' ? 'DELETE FROM entries WHERE id = ?'
                : 'UPDATE entries SET read = ' . (int)($action === 'read') . ' WHERE id = ?');
            $query->execute([$reference]);
            return;
        }
        $source = $this->dir . '/' . $id . '.json';
        $target = $this->dir . '/' . $reference . ($action === 'read' ? '-read' : '') . '.json';
        if ($action === 'delete' ? !unlink($source) : $source !== $target && (file_exists($target) || is_link($target) || !rename($source, $target))) {
            throw new RuntimeException('Cannot update submission.', 503);
        }
    }

    public function backup(): iterable
    {
        foreach ($this->ids() as $id) {
            yield ['id'=>$id, 'entry'=>$this->read($id)];
        }
    }

    public function restore(iterable $records): array
    {
        $known = array_fill_keys(array_map(self::reference(...), $this->ids()), true);
        $added = [];
        $skipped = 0;
        $this->database?->beginTransaction();
        try {
            foreach ($records as $record) {
                $id = $record['id'] ?? null;
                $entry = $record['entry'] ?? null;
                if (!is_string($id) || !preg_match(self::ID, $id) || !self::validEntry($entry)) {
                    throw new RuntimeException('Invalid form inbox backup.', 400);
                }
                $reference = self::reference($id);
                if (isset($known[$reference])) {
                    ++$skipped;
                    continue;
                }
                if (count($known) >= self::MAX_ENTRIES) throw new RuntimeException('Inbox full.', 503);
                if ($this->database) {
                    $query = $this->database->prepare('INSERT INTO entries (id,payload,read) VALUES (?,?,?)');
                    $query->execute([$reference, json_encode($entry, JSON_THROW_ON_ERROR), (int)str_ends_with($id, '-read')]);
                } else {
                    FormStorage::save($this->dir . '/' . $id . '.json', $entry);
                }
                $known[$reference] = true;
                $added[] = $id;
            }
            $this->database?->commit();
        } catch (\Throwable $error) {
            if ($this->database) {
                $this->database->rollBack();
            } else {
                foreach ($added as $id) @unlink($this->dir . '/' . $id . '.json');
            }
            throw $error;
        }
        return ['added'=>count($added),'skipped'=>$skipped,'total'=>count($known)];
    }

    public static function validEntry(mixed $entry): bool
    {
        if (!is_array($entry) || !is_array($entry['answers'] ?? null)) return false;
        foreach (['form','page','kind','received'] as $key) {
            if (!is_string($entry[$key] ?? null)) return false;
        }
        if (isset($entry['signupField']) && !is_string($entry['signupField'])) return false;
        if (isset($entry['replyAddress']) && !is_string($entry['replyAddress'])) return false;
        if (isset($entry['site']) && (!is_array($entry['site']) || !is_string($entry['site']['name'] ?? null)
            || !is_string($entry['site']['logo'] ?? null))) return false;
        if (isset($entry['department']) && !is_string($entry['department'])) return false;
        if (isset($entry['tags']) && (!is_array($entry['tags']) || !array_is_list($entry['tags'])
            || count($entry['tags']) > 8 || array_filter($entry['tags'], static fn($tag) => !is_string($tag)))) return false;
        foreach ($entry['answers'] as $answer) {
            if (!is_array($answer)) return false;
            foreach (['name','label','value'] as $key) if (!is_string($answer[$key] ?? null)) return false;
        }
        return true;
    }
}
