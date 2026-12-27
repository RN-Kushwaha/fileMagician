<?php
declare(strict_types=1);

namespace FileMagician\Modules\Releases\Services;

use FileMagician\Modules\Files\Services\Workspace;
use RuntimeException;

/** Journal first, then replace individual files. Recovery never overwrites an unrelated live edit. */
final class FilePublisher
{
    public function __construct(private ReleaseStore $store, private ReleaseTree $tree, private Workspace $live) {}

    private function preflight(array $changes, bool $rollback = false): void
    {
        $this->store->assertLive();
        $backupBytes = $growth = $added = $largest = 0;
        $parents = [];
        $root = $this->store->live;
        foreach ($changes as $path => $change) {
            $target = $this->tree->path($root, (string)$path);
            $parent = dirname($target);
            while (!is_dir($parent)) {
                if ($parent === $root) throw ReleaseTree::changed();
                $parents[$parent] = true;
                $parent = dirname($parent);
            }
            if (!is_writable($parent)) throw new RuntimeException("Cannot write the folder for $path.", 409);
            $before = $change[$rollback ? 'after' : 'before'];
            $after = $change[$rollback ? 'before' : 'after'];
            $size = $after['size'] ?? 0;
            $oldSize = $before['size'] ?? 0;
            $backupBytes += $oldSize;
            $largest = max($largest, $size);
            $growth += max(0, $size-$oldSize);
            if (!$before) ++$added;
        }
        // A deletion needs exclusive creation support to restore it later.
        if ($added || (!$rollback && in_array(null, array_column($changes, 'after'), true))) {
            $probe = $this->live->storage->stage();
            try {
                if (!function_exists('link') || !@touch($probe) || !@link($probe, "$probe-link")) {
                    throw new RuntimeException('The host must support hard links to add or restore files.', 409);
                }
            } finally {
                if (is_file("$probe-link")) unlink("$probe-link");
                if (is_file($probe)) unlink($probe);
            }
        }
        if ($growth || $added) $this->live->storage->reserve($growth, $added + count($parents));
        $this->store->checkSpace($largest + $growth + ($rollback ? 0 : $backupBytes));
        if (!$rollback) $this->store->reserve($backupBytes + strlen(json_encode($changes, JSON_THROW_ON_ERROR)));
    }

    public function publish(array $stage, array $review): array
    {
        $revision = $review['revision'];
        $changes = $review['changes'];
        $this->preflight($changes);
        $root = $this->store->stagePath($stage);
        $id = bin2hex(random_bytes(16));
        $backup = $this->store->dir . "/backup-$id";
        $record = $this->store->log(['id'=>$id,'method'=>'files','target'=>$this->store->target(),'attempted'=>0,
            'stage'=>$stage['id'],'name'=>$stage['name'],'created'=>microtime(true),
            'count'=>count($changes),'kept'=>$review['conflicts'],'revision'=>$revision,'retained'=>true], 'preparing');
        ReleaseStore::folder($backup);
        foreach ($changes as $path => $change) {
            if ($change['before']) {
                $path = (string)$path;
                ReleaseTree::copy($this->tree->path($this->store->live, $path), "$backup/" . hash('sha256', $path), $change['before'], 0600);
            }
        }
        $this->store->write('changes', $id, $changes);
        $record = $this->store->log($record, 'publishing');
        foreach ($changes as $path => $change) {
            $path = (string)$path;
            $source = $change['after'] ? $this->tree->path($root, $path) : null;
            $this->replace($path, $change['before'], $change['after'], $source, $record);
        }
        return $this->store->finish($record);
    }

    private function replace(string $path, ?array $expected, ?array $next, ?string $source, ?array &$publishing = null): void
    {
        $root = $this->store->live;
        $pending = $this->live->storage->stage();
        try {
            if ($source) ReleaseTree::copy($source, $pending, $next, $next['mode']);
            $this->store->assertLive();
            if ($this->tree->inspect($root, $path) !== $expected) throw ReleaseTree::changed();
            $target = $this->tree->path($root, $path, $next !== null);
            if ($publishing !== null) {
                // Advance a small write-ahead cursor only after the destination and copy pass validation.
                ++$publishing['attempted'];
                $this->store->write('release', $publishing['id'], $publishing);
            }
            if (!$next) {
                if (!@unlink($target)) throw new RuntimeException('Cannot remove the live file. Review recovery.', 503);
            } elseif (!$expected) {
                // Exclusive creation prevents an unexpected new file from being replaced.
                if (!@link($pending, $target)) throw new RuntimeException('Cannot add the new file. Check permissions and hard link support.', 409);
                unlink($pending);
            } elseif (!@rename($pending, $target)) {
                throw new RuntimeException('Cannot replace the live file. Review recovery.', 503);
            }
            if (function_exists('opcache_invalidate')) @opcache_invalidate($target, true);
            $this->live->changed($path);
            if ($this->tree->inspect($root, $path) !== $next) throw ReleaseTree::changed();
        } finally {
            if (is_file($pending)) unlink($pending);
        }
    }

    public function rollback(array $record): array
    {
        $this->store->assertLive();
        if (($record['target'] ?? null) !== $this->store->target()) {
            throw new RuntimeException('This release belongs to another live directory.', 409);
        }
        $id = $record['id'];
        $backup = $this->store->dir . "/backup-$id";
        if ($record['status'] === 'preparing') {
            $this->store->discard($backup);
            $this->store->discard($this->store->dir . "/changes-$id.json");
            $record['retained'] = false;
            $this->store->log($record, 'cancelled');
            return ['cancelled'=>true];
        }
        if (!$record['retained'] || !in_array($record['status'], ['published','publishing','recovering'], true)) {
            throw new RuntimeException('This release cannot be rolled back.', 409);
        }
        $changes = $this->store->read('changes', $id);
        if (count($changes) !== $record['count'] || !is_int($record['attempted']) || $record['attempted'] < 0
            || $record['attempted'] > count($changes) || ($record['status'] === 'published' && $record['attempted'] !== count($changes))) {
            throw new RuntimeException('Incomplete release journal. Check the private backup before continuing.', 409);
        }
        $changes = array_slice($changes, 0, $record['attempted'], true);
        $restore = [];
        foreach ($changes as $path => $change) {
            $path = (string)$path;
            $now = $this->tree->inspect($this->store->live, $path);
            if ($now === $change['before'] && $record['status'] !== 'published') continue;
            if ($now !== $change['after']) throw new RuntimeException("Live file changed since release: $path. Review it before recovery.", 409);
            $file = "$backup/" . hash('sha256', $path);
            if ($change['before'] && (realpath($file) !== $file || hash_file('sha256', $file) !== $change['before']['hash'])) {
                throw new RuntimeException('A release backup is missing or damaged. No recovery attempted.', 409);
            }
            $restore[$path] = $change;
        }
        if ($restore) $this->preflight($restore, true);
        $record = $this->store->log($record, 'recovering');
        foreach ($restore as $path => $change) {
            $path = (string)$path;
            $source = $change['before'] ? "$backup/" . hash('sha256', $path) : null;
            $this->replace($path, $change['after'], $change['before'], $source);
        }
        $this->store->log($record, 'rolled back');
        return ['restored'=>count($restore)];
    }
}
