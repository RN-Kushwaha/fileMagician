<?php
declare(strict_types=1);

/**
 * Hold the workspace lock and account for live files, retained revisions and trash.
 * Staging and history share the workspace filesystem for atomic publication.
 */
namespace FileMagician\Core\Storage;

use FileMagician\Core\Configuration\Config;
use RuntimeException;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

final class Storage
{
    private $lock;
    private string $history;
    public readonly ?Database $db;
    private int $bytes = 0;
    private int $entries = 0;
    private bool $measured = false;

    public function __construct(private string $root, bool $write, bool $wait = true)
    {
        $state = State::directory();
        if (str_starts_with($root . '/', $state . '/') || str_starts_with($state . '/', $root . '/')
            || stat($state)['dev'] !== stat($root)['dev']) {
            throw new RuntimeException('Use separate workspace and state directories on one filesystem.');
        }
        $this->db = Database::open();
        $this->lock = State::lock('workspace.lock', $write, $wait);
        if (!$this->lock) throw new RuntimeException('Workspace busy. Try again later.',429);
        $this->history = $state . '/history-' . hash('sha256', $root);
        if (is_link($this->history)) throw new RuntimeException('Invalid history directory.');
        if (!$write && (is_file($this->journal()) || $this->batchPending())) {
            // An interrupted extraction must be recovered before another request sees it.
            if (!flock($this->lock, $wait ? LOCK_EX : (LOCK_EX | LOCK_NB), $blocked)) {
                if ($blocked) throw new RuntimeException('Workspace recovery is busy.',429);
                throw new RuntimeException('Recovery lock failed.');
            }
            clearstatcache();
            $write = true;
        }
        if ($write && !is_dir($this->history) && !mkdir($this->history, 0700)) {
            throw new RuntimeException('Cannot create private history.');
        }
    }

    public function journal(): string
    {
        return $this->history . '/archive.jsonl';
    }

    public function publishing(): string
    {
        return $this->history . '/publishing';
    }

    public function imageEdits(): string
    {
        return $this->history . '/image-edits';
    }

    public function batchPending(): bool
    {
        $file = $this->publishing() . '/state.json';
        return is_file($file) && isset(json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['transaction']);
    }

    public function cleanup(): void
    {
        foreach (glob($this->history . '/pending-*') as $path) self::discard($path);
    }

    /** Measure once under the lock, then charge each staged file or streamed chunk to this request. */
    public function reserve(int $bytes, int $entries = 1, ?callable $onDirectory = null): void
    {
        if (!$this->measured) {
            $this->measured = true;
            $this->entries = $this->bytes = 0;
            $this->measure($this->root, onDirectory: $onDirectory);
            // A read-only backup can precede the first mutation in this workspace.
            if (is_dir($this->history)) $this->measure($this->history);
        }
        $this->bytes += $bytes;
        $this->entries += $entries;
        $limit = (int) (Config::get('FM_QUOTA_BYTES') ?: 1073741824);
        if ($this->entries > 10000 || $this->bytes > $limit) {
            throw new RuntimeException('Storage limit reached. Review workspace and private history.', 507);
        }
    }

    private function measure(string $path, int $depth = 0, bool $enforceLimit = true,
        ?callable $onDirectory = null, ?MetadataIndex $index = null): void
    {
        if ($depth > 40) throw new RuntimeException('Directory nesting limit exceeded.', 413);
        $flags = \FilesystemIterator::CURRENT_AS_PATHNAME | \FilesystemIterator::SKIP_DOTS;
        $children = 0;
        foreach (new \FilesystemIterator($path, $flags) as $entry) {
            ++$children; // Folder capacity counts links too, even though we never follow them.
            $stat = @lstat($entry);
            if (!$stat) throw new RuntimeException('Could not measure workspace storage.', 507);
            $type = $stat['mode'] & 0170000;
            if ($type === 0120000) continue;
            ++$this->entries;
            if ($type === 0100000) {
                $this->bytes += $index
                    ? $index->lookup($entry, $stat, static fn() => [$stat['size']])[0]
                    : $stat['size'];
            }
            if ($enforceLimit && $this->entries > 10000) throw new RuntimeException('Storage entry limit reached.', 507);
            if ($type === 0040000) $this->measure($entry, $depth + 1, $enforceLimit, $onDirectory, $index);
        }
        if ($onDirectory !== null) $onDirectory($path, $children);
    }

    public function stage(): string
    {
        return $this->history . '/pending-' . bin2hex(random_bytes(12));
    }

    /** Replace a file using the caller's staging path, permissions and lock. */
    public static function replaceStagedFile(string $stage, string $path, #[\SensitiveParameter] string $data, ?int $mode = null): bool
    {
        try {
            return file_put_contents($stage, $data) === strlen($data)
                && ($mode === null || chmod($stage, $mode)) && rename($stage, $path);
        } finally {
            if (is_file($stage)) unlink($stage);
        }
    }

    public static function discard(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach (new \FilesystemIterator($path) as $entry) self::discard($entry->getPathname());
            rmdir($path);
        }
    }

    /** Optional read-side index for profiling. Quota reservations always use fresh totals. */
    public function usage(?MetadataIndex $index = null): array
    {
        $this->measured = $index === null;
        $this->entries = $this->bytes = 0;
        $this->measure($this->root, 0, false, index:$index);
        $live = $this->bytes;
        if (is_dir($this->history)) $this->measure($this->history, 0, false, index:$index);
        $index?->save();
        return ['files'=>$live, 'history'=>$this->bytes - $live, 'entries'=>$this->entries,
            'quota'=>(int)(Config::get('FM_QUOTA_BYTES') ?: 1073741824)];
    }

    private function folder(string $id): string
    {
        if (!preg_match('/^\d{8}-\d{6}-[a-f0-9]{12}$/D', $id)) throw new RuntimeException('Invalid recovery ID.', 400);
        $dir = $this->history . '/' . $id;
        if (is_link($dir) || is_link($dir . '/item')) throw new RuntimeException('Invalid recovery directory.');
        return $dir;
    }

    /** A small generation key lets SQLite catch up even after an interval in file-only mode. */
    private function invalidate(): void
    {
        if (file_put_contents(dirname($this->history) . '/generation-' . basename($this->history), bin2hex(random_bytes(16))) !== 32) {
            throw new RuntimeException('Could not invalidate history index.');
        }
    }

    public function indexHistory(): void
    {
        $db = $this->db?->users();
        if (!$db) return;
        $file = dirname($this->history) . '/generation-' . basename($this->history);
        $stamp = is_file($file) ? file_get_contents($file) : 'legacy';
        $key = 'history-' . $db->scope;
        if ($db->value('SELECT value FROM settings WHERE name=?', [$key]) === $stamp) return;
        $db->transaction(function () use ($db,$key,$stamp) {
            $db->run('DELETE FROM history WHERE scope=?', [$db->scope]);
            foreach ($this->historyRows() as $row) {
                $db->run('INSERT INTO history(scope,id,path,action,at) VALUES(?,?,?,?,?)',
                    [$db->scope, $row['id'], $row['path'], $row['action'], $row['at']]);
            }
            $db->run('INSERT OR REPLACE INTO settings VALUES(?,?)', [$key,$stamp]);
        });
    }

    public function retain(string $id, string $path, bool $delete): string
    {
        $key = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6));
        $dir = $this->folder($key);
        $data = json_encode(['path'=>$id, 'action'=>$delete ? 'delete' : 'save'], JSON_THROW_ON_ERROR);
        $this->reserve(strlen($data), 2);
        $this->invalidate();
        if (!mkdir($dir, 0700) || file_put_contents($dir . '/info.json', $data) !== strlen($data)) {
            throw new RuntimeException('Cannot record recovery metadata.');
        }
        if (!($delete ? rename($path, $dir . '/item') : link($path, $dir . '/item'))) {
            self::discard($dir);
            throw new RuntimeException('Could not preserve original.');
        }
        return $key;
    }

    /** The file-only browser and the optional SQLite index use the same metadata. */
    public function historyRows(): iterable
    {
        foreach (glob($this->history . '/*/info.json') as $file) {
            $id = basename(dirname($file));
            if (!is_link($file) && file_exists($this->folder($id) . '/item')) {
                $record = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
                yield ['id'=>$id, 'path'=>$record['path'], 'at'=>filemtime($file), 'action'=>$record['action']];
            }
        }
    }

    public function records(): iterable
    {
        foreach ($this->historyRows() as $row) {
            yield $row['id'] => ['path'=>$row['path'], 'action'=>$row['action']];
        }
    }

    private function original(string $key): string
    {
        $dir = $this->folder($key);
        $file = $dir . '/info.json';
        if (!is_file($file) || is_link($file) || !file_exists($dir . '/item')) {
            throw new RuntimeException('Unknown recovery ID.', 404);
        }
        return json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['path'];
    }

    public function compare(RecoveryWorkspace $workspace, string $key): array
    {
        $path = $this->original($key);
        $read = static function (string $file): string {
            if (!is_file($file) || filesize($file) > 524288) throw new RuntimeException('Compare text files up to 512 KiB.', 413);
            $text = file_get_contents($file, false, null, 0, 524289);
            if ($text !== false && strlen($text) > 524288) throw new RuntimeException('Compare text files up to 512 KiB.', 413);
            if ($text === false || str_contains($text, "\0") || !preg_match('//u', $text)) {
                throw new RuntimeException('Comparison requires UTF-8 text.', 415);
            }
            return $text;
        };
        $previous = $read($this->folder($key) . '/item');
        try {
            $current = $read($workspace->file($path));
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 404) throw $e;
            $current = null;
        }
        Database::log('compare', $path);
        return compact('path', 'previous', 'current');
    }

    public function recover(RecoveryWorkspace $workspace, string $key, string $name = ''): string
    {
        $path = $this->original($key);
        $parent = WorkspacePaths::parent($path);
        if ($name === '') $name = basename($path);
        $target = $workspace->destination($parent, $name);
        $dir = $this->folder($key);
        $this->invalidate();
        if (!rename($dir . '/item', $target)) throw new RuntimeException('Restore failed.');
        self::discard($this->folder($key));
        $restored = $workspace->child($parent, $name);
        $workspace->changed($restored);
        Database::log('restore', $path, 200, $restored);
        return $restored;
    }

    public function purge(string $key): void
    {
        $path = $this->original($key);
        $this->invalidate();
        self::discard($this->folder($key));
        Database::log('purge', $path);
    }
}
