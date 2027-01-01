<?php
declare(strict_types=1);

namespace FileMagician\Modules\Forms\Repositories;

use PDO;
use RuntimeException;

final class FormEntries
{
    private const ID = '/^\d{10}-[a-f0-9]{24}(?:-read)?$/D';
    private const MAX_ENTRIES = 5000;

    private readonly SiteDatabase $db;

    public function __construct(string $dir)
    {
        $this->db = SiteDatabase::open($dir);
    }

    public static function reference(string $id): string
    {
        return str_ends_with($id, '-read') ? substr($id, 0, -5) : $id;
    }

    public function ids(bool $unread = false): array
    {
        $query = "SELECT id || CASE WHEN read = 1 THEN '-read' ELSE '' END FROM entries";
        return $this->db->run($query . ($unread ? ' WHERE read = 0' : '') . ' ORDER BY id DESC')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function read(string $id): ?array
    {
        if (!preg_match(self::ID, $id)) return null;
        $text = $this->db->run('SELECT payload FROM entries WHERE id = ? AND read = ?',
            [self::reference($id), (int)str_ends_with($id, '-read')])->fetchColumn();
        return $text === false ? null : json_decode($text, true, 24, JSON_THROW_ON_ERROR);
    }

    public function add(string $id, array $entry): void
    {
        if (!preg_match(self::ID, $id)) throw new RuntimeException('Invalid submission.', 400);
        $insert = $this->db->run('INSERT INTO entries (id,payload,read)
            SELECT ?,?,? WHERE (SELECT count(*) FROM entries) < ' . self::MAX_ENTRIES,
            [self::reference($id), json_encode($entry, JSON_THROW_ON_ERROR), (int)str_ends_with($id, '-read')]);
        if (!$insert->rowCount()) throw new RuntimeException('Inbox full.', 503);
    }

    public function change(string $id, string $action): void
    {
        if (!in_array($action, ['read','unread','delete'], true) || !preg_match(self::ID, $id)) {
            throw new RuntimeException('Invalid submission or action.', 400);
        }
        $sql = $action === 'delete' ? 'DELETE FROM entries' : 'UPDATE entries SET read = ' . (int)($action === 'read');
        $result = $this->db->run($sql . ' WHERE id=? AND read=?', [self::reference($id), (int)str_ends_with($id,'-read')]);
        if (!$result->rowCount()) throw new RuntimeException('Submission changed. Refresh the inbox.', 409);
    }

    public function backup(): iterable
    {
        return $this->records();
    }

    public function total(bool $unread): int
    {
        return (int)$this->db->run('SELECT count(*) FROM entries' . ($unread ? ' WHERE read=0' : ''))->fetchColumn();
    }

    public function records(bool $unread = false, int $limit = self::MAX_ENTRIES, int $offset = 0): iterable
    {
        $sql = 'SELECT id,read,payload FROM entries' . ($unread ? ' WHERE read=0' : '') . ' ORDER BY id DESC LIMIT ? OFFSET ?';
        foreach ($this->db->run($sql, [$limit, $offset]) as $row) {
            yield ['id'=>$row['id'] . ($row['read'] ? '-read' : ''), 'entry'=>json_decode($row['payload'], true, 24, JSON_THROW_ON_ERROR)];
        }
    }

    public function restore(iterable $records): array
    {
        return $this->db->transaction(function () use ($records) {
            $known = array_fill_keys(array_map(self::reference(...), $this->ids()), true);
            $added = $skipped = 0;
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
                $this->add($id, $entry);
                $known[$reference] = true;
                ++$added;
            }
            return ['added'=>$added,'skipped'=>$skipped,'total'=>count($known)];
        });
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
