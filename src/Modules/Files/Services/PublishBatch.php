<?php
declare(strict_types=1);

namespace FileMagician\Modules\Files\Services;

use FileMagician\Core\Storage\Storage;
use FileMagician\Core\Storage\WorkspacePaths;
use RuntimeException;
use Throwable;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    http_response_code(404);
    exit;
}

/** The workspace lock covers the queue, journal and destination checks. */
final class PublishBatch
{
    private const LIMIT = 20;
    private const HISTORY_LIMIT = 10;
    private readonly string $directory;
    private array $state;

    public function __construct(private readonly Workspace $workspace)
    {
        $this->directory = $workspace->storage->publishing();
        if (is_link($this->directory)) throw new RuntimeException('Invalid publish storage.');
        $path = $this->directory . '/state.json';
        $this->state = is_file($path)
            ? json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)
            : ['queue'=>[], 'history'=>[]];
    }

    private function write(array $state): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0700)) {
            throw new RuntimeException('Could not create private publish storage.');
        }
        $temp = $this->directory . '/state.tmp';
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        if (file_put_contents($temp, $json) !== strlen($json) || !rename($temp, $this->directory . '/state.json')) {
            throw new RuntimeException('Could not record publish state.');
        }
        $this->state = $state;
    }

    public function hasQueuedChanges(): bool
    {
        return !empty($this->state['queue']);
    }

    public function listing(): array
    {
        $queue = array_map(static fn($entry) => array_intersect_key($entry, array_flip(['id','kind','before','after','bytes','token'])), $this->state['queue']);
        $history = array_map(static fn($batch) => ['id'=>$batch['id'], 'at'=>$batch['at'],
            'files'=>array_column($batch['entries'], 'id'), 'rolledBack'=>$batch['rolledBack']], $this->state['history']);
        return ['queue'=>array_values($queue), 'history'=>array_values(array_reverse($history)),
            'recoveryConflicts'=>$this->state['recoveryConflicts'] ?? []];
    }

    /** Open immutable blobs under the workspace lock. An unlink cannot change the open snapshot. */
    public function openPreview(string $token): array
    {
        foreach ($this->state['queue'] as $entry) {
            if ($entry['token'] !== $token || $entry['kind'] !== 'text') continue;
            $live = $this->live($entry['id']);
            $conflict = $live['revision'] !== $entry['before'];
            return ['content'=>$this->openBlob($token),
                'base'=>isset($entry['baseline']) ? $this->openBlob($entry['baseline']) : '',
                'conflict'=>$conflict];
        }
        throw new RuntimeException('Staged text was not found.', 404);
    }

    private function openBlob(string $token)
    {
        $path = $this->blob($token);
        if (is_link($path) || !is_file($path) || filesize($path) > 16777216 || !($stream = fopen($path, 'rb'))) {
            throw new RuntimeException('Staged text is unavailable.', 409);
        }
        return $stream;
    }

    private function blob(string $token): string
    {
        return $this->directory . '/blob-' . $token;
    }

    public function queued(string $id): bool
    {
        return in_array(strtolower($id), array_map('strtolower', array_keys($this->state['queue'])), true);
    }

    public function imageRevision(string $id): ?string
    {
        $entry = $this->state['queue'][$id] ?? [];
        return !empty($entry['imageEdit']) ? $entry['after'] : null;
    }

    public function updateStagedImage(string $id, string $data, ?string $revision): void
    {
        $pending = $this->imageRevision($id);
        if ($pending === null || $pending !== $revision) {
            throw new RuntimeException('The staged image changed. Reopen it before saving.', 409);
        }
        $this->stage([['id'=>$id, 'kind'=>'upload', 'imageEdit'=>true, 'before'=>null,
            'data'=>$data, 'bytes'=>strlen($data)]]);
    }

    public function stageText(string $id, ?string $content, bool $new, ?string $revision, string $staged): array
    {
        if (($this->state['queue'][$id]['token'] ?? '') !== $staged) {
            throw new RuntimeException('A staged change already exists or was replaced. Open it from the Publish queue.', 428);
        }
        $data = Workspace::textData($id, $content);
        $live = $this->live($id);
        if ($new ? $live['revision'] !== null : (!$revision || $live['revision'] !== $revision)) {
            throw new RuntimeException('File changed. Compare the draft with the current file.', 409);
        }
        return $this->stage([['id'=>$id,'kind'=>'text','before'=>$new ? null : $revision,
            'bytes'=>strlen($data),'data'=>$data]]);
    }

    /** Take ownership of validated upload files only after every destination has been chosen. */
    public function stageUploads(array $uploads): array
    {
        return $this->stage($uploads);
    }

    public function stageReplacements(array $edits): array
    {
        foreach ($edits as $entry) {
            if ($this->queued($entry['id'])) throw new RuntimeException('A change is already staged for ' . $entry['id'] . '.', 409);
            if ($this->live($entry['id'])['revision'] !== $entry['before']) {
                throw new RuntimeException('File changed: ' . $entry['id'], 409);
            }
        }
        return $this->stage($edits);
    }

    private function stage(array $entries): array
    {
        $next = $this->state;
        $ids = array_unique([...array_keys($next['queue']), ...array_column($entries, 'id')]);
        $count = count($ids);
        if ($count !== count(array_unique(array_map('strtolower', $ids)))) {
            throw new RuntimeException('Two staged paths differ only in letter case.', 409);
        }
        if ($count > self::LIMIT) throw new RuntimeException('A publish batch can hold up to 20 files.', 413);
        foreach ($entries as $entry) {
            if (isset($next['queue'][$entry['id']]) && $next['queue'][$entry['id']]['kind'] !== $entry['kind']) {
                throw new RuntimeException('A different change is staged for ' . $entry['id'] . '.', 409);
            }
        }
        $bytes = array_sum(array_column($entries, 'bytes'));
        foreach ($entries as $entry) {
            if ($entry['kind'] === 'text' && $entry['before'] !== null) {
                $size = filesize($this->workspace->file($entry['id']));
                if ($size > 16777216) throw new RuntimeException('Text exceeds 16 MiB.', 413);
                $bytes += $size;
            }
        }
        $this->workspace->storage->reserve($bytes, count($entries) * 2 + 2);
        if (!is_dir($this->directory) && !mkdir($this->directory, 0700)) throw new RuntimeException('Cannot stage files.');
        $created = [];
        try {
            foreach ($entries as $entry) {
                $token = bin2hex(random_bytes(16));
                $path = $this->blob($token);
                $created[] = $path;
                $written = isset($entry['temporary'])
                    ? move_uploaded_file($entry['temporary'], $path)
                    : file_put_contents($path, $entry['data']) === $entry['bytes'];
                if (!$written || !chmod($path, 0600)) throw new RuntimeException('Could not stage file.');
                if ($entry['kind'] === 'text' && $entry['before'] !== null) {
                    $entry['baseline'] = bin2hex(random_bytes(16));
                    $baseline = $this->blob($entry['baseline']);
                    $created[] = $baseline;
                    if (!copy($this->workspace->file($entry['id']), $baseline) || !chmod($baseline, 0600)
                        || $this->digest($baseline) !== $entry['before']) {
                        throw new RuntimeException('File changed while staging.', 409);
                    }
                }
                unset($entry['temporary'], $entry['data']);
                $next['queue'][$entry['id']] = $entry + ['token'=>$token, 'after'=>$this->digest($path)];
            }
            $this->write($next);
        } catch (Throwable $error) {
            foreach ($created as $path) Storage::discard($path);
            throw $error;
        }
        $this->cleanup();
        return $this->listing();
    }

    public function discard(string $token): array
    {
        $next = $this->state;
        foreach ($next['queue'] as $id => $entry) {
            if ($entry['token'] !== $token) continue;
            unset($next['queue'][$id]);
            $this->write($next);
            $this->cleanup();
            return $this->listing();
        }
        throw new RuntimeException('The publish queue changed. Refresh the review.', 409);
    }

    public function publish(string $reviewed): array
    {
        $entries = array_values($this->state['queue']);
        if (!$entries || implode(',', array_column($entries, 'token')) !== $reviewed) {
            throw new RuntimeException('The publish queue changed. Refresh and review it again.', 409);
        }
        $batch = ['id'=>bin2hex(random_bytes(16)), 'at'=>time(), 'rolledBack'=>false, 'entries'=>[]];
        $bytes = 0;
        foreach ($entries as $entry) {
            $live = $this->live($entry['id'], $entry['before'] === null);
            if ($live['revision'] !== $entry['before']) return ['conflict'=>$entry['id']];
            $bytes += $entry['bytes'];
            $batch['entries'][] = $entry + ['original'=>$entry['baseline'] ?? null, 'mode'=>$live['mode'] ?? 0644];
        }
        $this->workspace->storage->reserve($bytes, count($entries) * 2 + 2);
        $this->write($this->state + ['transaction'=>['batch'=>$batch, 'rollback'=>false, 'attempted'=>0]]);
        $next = $this->state;
        unset($next['transaction']);
        $next['queue'] = [];
        $next['history'][$batch['id']] = $batch;
        $next['history'] = array_slice($next['history'], -self::HISTORY_LIMIT, null, true);
        $this->execute($batch, false, $next);
        $this->cleanup();
        return $this->listing() + ['batch'=>$batch['id'], 'published'=>$this->published($batch)];
    }

    public function rollback(string $id): array
    {
        $batch = $this->state['history'][$id] ?? null;
        if (!$batch || $batch['rolledBack']) throw new RuntimeException('Published batch not found.', 404);
        $extra = 0;
        foreach ($batch['entries'] as $entry) {
            $live = $this->live($entry['id']);
            if ($live['revision'] !== $entry['after'] || $live['mode'] !== $entry['mode']) return ['conflict'=>$entry['id']];
            if ($entry['original']) $extra = max($extra, filesize($this->blob($entry['original'])));
        }
        $this->workspace->storage->reserve($extra, 2);
        $this->write($this->state + ['transaction'=>['batch'=>$batch, 'rollback'=>true, 'attempted'=>0]]);
        $next = $this->state;
        unset($next['transaction']);
        $next['history'][$id]['rolledBack'] = true;
        $this->execute($batch, true, $next);
        return $this->listing() + ['restored'=>array_column($batch['entries'], 'id')];
    }

    public function cleanup(): void
    {
        $used = [];
        $lists = [$this->state['queue'], ...array_column($this->state['history'], 'entries')];
        foreach ($lists as $entries) {
            foreach ($entries as $entry) {
                foreach (['token','baseline','original'] as $field) {
                    if (isset($entry[$field])) $used[$this->blob($entry[$field])] = true;
                }
            }
        }
        foreach (glob($this->directory . '/blob-*') as $path) {
            if (!isset($used[$path])) Storage::discard($path);
        }
    }

    private function published(array $batch): array
    {
        return array_map(static fn($entry) => ['id'=>$entry['id'], 'revision'=>$entry['after'], 'token'=>$entry['token']], $batch['entries']);
    }

    private function execute(array $batch, bool $rollback, array $next): void
    {
        try {
            foreach ($batch['entries'] as $index => $entry) {
                $progress = $this->state;
                $progress['transaction']['attempted'] = $index + 1;
                $this->write($progress);
                $this->apply($entry, $rollback);
            }
            $this->write($next);
        } catch (Throwable $error) {
            $this->recover();
            throw $error;
        }
        $this->workspace->changed(...array_column($batch['entries'], 'id'));
        \FileMagician\Core\Storage\Database::log($rollback ? 'batch_rollback' : 'batch_publish', $batch['id']);
    }

    /** Undo an interrupted operation. An external edit is never silently overwritten. */
    public function recover(): void
    {
        $transaction = $this->state['transaction'] ?? null;
        if (!$transaction) return;
        $rollback = $transaction['rollback'];
        $conflicts = [];
        $attempted = array_slice($transaction['batch']['entries'], 0, $transaction['attempted']);
        foreach (array_reverse($attempted) as $entry) {
            try { $revision = $this->live($entry['id'])['revision']; }
            catch (RuntimeException $error) {
                if (!in_array($error->getCode(), [400,403,404,409], true)) throw $error;
                $conflicts[] = $entry['id'];
                continue;
            }
            $starting = $rollback ? $entry['after'] : $entry['before'];
            $ending = $rollback ? $entry['before'] : $entry['after'];
            if ($revision === $starting) continue;
            if ($revision !== $ending) { $conflicts[] = $entry['id']; continue; }
            $this->apply($entry, !$rollback);
        }
        $next = $this->state;
        unset($next['transaction']);
        if ($conflicts) $next['recoveryConflicts'] = $conflicts;
        $this->write($next);
        $this->workspace->changed(...array_column($attempted, 'id'));
    }

    private function apply(array $entry, bool $rollback): void
    {
        $live = $this->live($entry['id']);
        $expected = $rollback ? $entry['after'] : $entry['before'];
        if ($live['revision'] !== $expected) throw new RuntimeException('File changed: ' . $entry['id'], 409);
        $token = $rollback ? $entry['original'] : $entry['token'];
        if ($token === null) {
            if (!unlink($live['path'])) throw new RuntimeException('Could not remove published file.');
            return;
        }
        $stage = $this->workspace->storage->stage();
        try {
            if (!copy($this->blob($token), $stage) || !chmod($stage, $entry['mode'])) {
                throw new RuntimeException('Could not prepare file for publication.');
            }
            $target = $this->live($entry['id']);
            if ($target['revision'] !== $expected) throw new RuntimeException('File changed: ' . $entry['id'], 409);
            $written = $expected === null ? @link($stage, $target['path']) : @rename($stage, $target['path']);
            if (!$written) throw new RuntimeException('Could not update ' . $entry['id'] . '.', 409);
        } finally {
            Storage::discard($stage);
        }
    }

    private function live(string $id, bool $addsEntry = false): array
    {
        clearstatcache(true);
        try {
            $path = $this->workspace->file($id);
        } catch (RuntimeException $error) {
            if ($error->getCode() !== 404) throw $error;
            return ['path'=>$this->workspace->destination(WorkspacePaths::parent($id), basename($id), $addsEntry),
                'revision'=>null,'mode'=>null];
        }
        return ['path'=>$path, 'revision'=>$this->digest($path), 'mode'=>fileperms($path) & 0777];
    }

    private function digest(string $path): string
    {
        $digest = hash_file('sha256', $path);
        if ($digest === false) throw new RuntimeException('Could not read file revision.');
        return $digest;
    }
}
