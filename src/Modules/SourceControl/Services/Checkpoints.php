<?php
declare(strict_types=1);

namespace FileMagician\Modules\SourceControl\Services;

use FileMagician\Core\Storage\MetadataIndex;
use FileMagician\Core\Storage\Storage;
use FileMagician\Core\Storage\WorkspacePaths;
use FileMagician\Modules\Files\Services\Workspace;
use FileMagician\Modules\SourceControl\Providers\Git;
use RuntimeException;

final class Checkpoints
{
    private Git|Snapshots $store;
    private string $backend;
    private string $dir;
    // Allow up to 1 MiB of decoded text on each side of a comparison.
    private const PREVIEW = 1024 * 1024;

    public function __construct(private Workspace $workspace)
    {
        $history = dirname($workspace->storage->journal());
        $git = new Git("$history/checkpoints.git");
        $useGit = !is_dir("$history/snapshots") && $git->available();
        if (!$useGit && is_dir("$history/checkpoints.git")) throw new RuntimeException('Restore Git access to open this workspace’s existing checkpoints.', 503);
        $this->backend = $useGit ? 'Git' : 'Snapshots';
        $this->dir = $history . ($useGit ? '/checkpoints.git' : '/snapshots');
        $this->store = $useGit ? $git : new Snapshots($this->dir);
        if ($useGit) $git->loadHead();
    }

    public static function conflict(): RuntimeException
    {
        return new RuntimeException('Files or checkpoints changed. Refresh and review your selection again.', 409);
    }

    private function open(string $id)
    {
        clearstatcache(true);
        $file = $this->workspace->file($id);
        $stream = @fopen($file, 'rb');
        if (!$stream) throw new RuntimeException('Could not read workspace file.');
        $stat = fstat($stream);
        clearstatcache(true);
        try {
            $current = lstat($this->workspace->file($id));
            if (!$current || $stat['dev'] !== $current['dev'] || $stat['ino'] !== $current['ino'] || ($stat['mode'] & 0170000) !== 0100000) throw self::conflict();
            return $stream;
        } catch (\Throwable $error) {
            fclose($stream);
            throw $error;
        }
    }

    private function digest(int $size): \HashContext
    {
        if ($this->backend === 'Snapshots') return hash_init('sha256');
        $hash = hash_init('sha1');
        hash_update($hash, "blob $size\0");
        return $hash;
    }

    private function eligible(string $name): bool
    {
        $name = strtolower($name);
        return $name !== '' && $name[0] !== '.' && !in_array($name, ['node_modules','vendor'], true)
            && !preg_match('/\.(?:log|env|pem|key|p12|pfx)$/D', $name);
    }

    private function fingerprint(string $id, bool $preview = false): array
    {
        $file = $this->open($id);
        try {
            $size = fstat($file)['size'];
            $hash = $this->digest($size);
            if ($preview && $size <= self::PREVIEW) {
                // Verify exactly the bytes returned to the client, without reopening the path.
                $text = stream_get_contents($file, $size + 1);
                if ($text === false || strlen($text) !== $size) throw self::conflict();
                hash_update($hash, $text);
                return ['size'=>$size, 'hash'=>hash_final($hash), 'text'=>$text];
            }
            if (hash_update_stream($hash, $file) !== $size) throw self::conflict();
            return ['size'=>$size, 'hash'=>hash_final($hash)];
        } finally {
            fclose($file);
        }
    }

    private function scan(?array $selected = null, ?MetadataIndex $index = null): array
    {
        clearstatcache(true);
        $files = [];
        $pending = ['/'];
        $count = 0;
        while ($pending) {
            foreach ($this->workspace->nodes(array_pop($pending)) as $node) {
                if (++$count > 10000) throw new RuntimeException('Source control supports up to 10,000 workspace entries.', 413);
                if (!$this->eligible($node['text'])) continue;
                $id = $node['id'];
                if ($node['children']) {
                    $pending[] = $id;
                    continue;
                }
                // Retain the full membership and limit checks, but only read selected contents on save.
                if ($selected !== null && !isset($selected[$id])) continue;
                if ($index) {
                    $path = $this->workspace->file($id);
                    $stat = @lstat($path);
                    if ($stat && is_readable($path)) {
                        $files[$id] = $index->lookup($id, $stat, fn() => $this->fingerprint($id));
                        continue;
                    }
                }
                $files[$id] = $this->fingerprint($id);
            }
        }
        return $files;
    }

    public function status(): array
    {
        $base = $this->store->baseline();
        $index = MetadataIndex::open($this->workspace->path('/'), 'status-' . $this->backend);
        try {
            $changes = $this->changes($base['files'], $this->scan(index:$index));
            $index?->save();
        } finally {
            $index?->close();
        }
        return ['backend'=>$this->backend, 'head'=>$base['id'], 'message'=>$base['message'], 'changes'=>$changes];
    }

    private function changes(array $previous, array $live): array
    {
        $changes = [];
        $paths = array_keys($live + $previous);
        sort($paths, SORT_STRING);
        foreach ($paths as $path) {
            $old = $previous[$path] ?? null;
            $new = $live[$path] ?? null;
            if (($new['hash'] ?? '') === ($old['hash'] ?? '')) continue;
            $changes[] = ['path'=>(string)$path,'kind'=>!$new ? 'Deleted' : ($old ? 'Modified' : 'Added'), 'hash'=>$new['hash'] ?? ''];
        }
        return $changes;
    }

    public function history(string $cursor): array
    {
        return $this->store->history($cursor);
    }

    public function compare(string $from, string $to, ?string $path): array
    {
        $before = $this->store->checkpoint($from)['files'];
        $after = $from === $to ? $before : $this->store->checkpoint($to)['files'];
        if ($path === null) return ['changes'=>$this->changes($before, $after)];
        return $this->savedFileDiff($before[$path] ?? null, $after[$path] ?? null);
    }

    private function savedFileDiff(?array $old, ?array $new): array
    {
        if (!$old && !$new) throw new RuntimeException('File absent from checkpoint.', 404);
        $sizes = ['before'=>$old['size'] ?? null, 'after'=>$new['size'] ?? null];
        return max($sizes) > self::PREVIEW ? $sizes + ['summary'=>'Text preview limit is 1 MiB per version.']
            : $this->textDiff($sizes, $old ? $this->store->preview($old) : '', $new ? $this->store->preview($new) : '');
    }

    public function historical(string $id, ?string $path): array
    {
        $record = $this->store->checkpoint($id);
        $parent = $record['parent'] === '' ? [] : $this->store->checkpoint($record['parent'])['files'];
        if ($path === null) {
            return ['id'=>$id, 'at'=>$record['at'], 'message'=>$record['message'],
                'changes'=>$this->changes($parent, $record['files']),
                'files'=>array_map('strval', array_keys($record['files']))];
        }
        $old = $parent[$path] ?? null;
        $new = $record['files'][$path] ?? null;
        $data = $this->savedFileDiff($old, $new);
        $source = $new ? $id : $record['parent'];
        try {
            $current = $this->restoreTarget($path);
        } catch (RuntimeException $error) {
            if ($error->getCode() !== 409) throw $error;
            return $data + ['restoreNotice'=>$error->getMessage()];
        }
        if (($new ?? $old)['hash'] === $current) return $data + ['restoreNotice'=>'Workspace already contains this version.'];
        return $data + ['source'=>$source,'expected'=>$current];
    }

    /** Resolve each existing ancestor before treating any missing suffix as a new path. */
    private function restoreTarget(string $path): string
    {
        $parent = '/';
        $parts = explode('/', $path);
        $missing = false;
        foreach ($parts as $i=>$part) {
            if (!$this->eligible($part)) throw new RuntimeException('Excluded file.', 404);
            $parent = $this->workspace->child($parent,$part);
            if ($missing) continue;
            try {
                $resolved = $this->workspace->path($parent);
            } catch (RuntimeException $error) {
                if ($error->getCode() === 404) {
                    $missing = true;
                    continue;
                }
                if ($error->getCode() === 400) throw new RuntimeException('A workspace path component blocks this restore.', 409);
                throw $error;
            }
            if ($i === count($parts)-1 ? !is_file($resolved) : !is_dir($resolved)) {
                throw new RuntimeException('A workspace path component blocks this restore.', 409);
            }
        }
        return $missing ? '' : $this->fingerprint($path)['hash'];
    }

    public function restore(string $id, string $path, string $expected): array
    {
        $file = $this->store->checkpoint($id)['files'][$path] ?? null;
        if (!$file) throw new RuntimeException('File absent from checkpoint.', 404);
        if ($expected !== $this->restoreTarget($path)) throw self::conflict();
        if ($file['hash'] === $expected) return ['path'=>$path];
        $storage = $this->workspace->storage;
        $storage->reserve($file['size']);
        $stage = $storage->stage();
        $directories = [];
        try {
            $stream = fopen($stage,'x+b');
            if (!$stream) throw new RuntimeException('Cannot stage restored file.');
            try {
                $this->store->export($file,$stream);
                rewind($stream);
                $hash = $this->digest($file['size']);
                if (hash_update_stream($hash,$stream) !== $file['size'] || hash_final($hash) !== $file['hash']) {
                    throw new RuntimeException('Incomplete checkpoint data.');
                }
            } finally {
                fclose($stream);
            }
            if ($expected !== $this->restoreTarget($path)) throw self::conflict();
            if ($expected !== '') {
                $target = $this->workspace->file($path);
                if (!chmod($stage,fileperms($target) & 0777)) throw new RuntimeException('Cannot preserve file permissions.');
                $storage->retain($path,$target,false);
                if (!rename($stage,$target)) throw new RuntimeException('Cannot replace workspace file.');
            } else {
                $parts = explode('/',$path);
                $name = array_pop($parts);
                $parent = '/';
                foreach ($parts as $part) {
                    $child = $this->workspace->child($parent,$part);
                    try {
                        $this->workspace->path($child);
                    } catch (RuntimeException $error) {
                        if ($error->getCode() !== 404) throw $error;
                        $this->workspace->create($parent,$part,true);
                        $directories[] = $this->workspace->path($child);
                    }
                    $parent = $child;
                }
                $target = $this->workspace->destination($parent,$name);
                if (!@link($stage,$target)) throw new RuntimeException('Cannot create restored file. Refresh and retry.', 409);
            }
        } catch (\Throwable $error) {
            foreach (array_reverse($directories) as $dir) @rmdir($dir);
            throw $error;
        } finally {
            Storage::discard($stage);
        }
        $this->workspace->changed($path);
        return ['path'=>$path];
    }

    /** Revert the selected workspace version, rejecting stale source-control rows. */
    public function revert(string $path, string $head, string $hash): array
    {
        $base = $this->store->baseline();
        if ($head !== $base['id']) throw self::conflict();
        foreach (explode('/', $path) as $part) {
            WorkspacePaths::checkName($part);
            if (!$this->eligible($part)) throw new RuntimeException('Excluded file.', 404);
        }
        if ($hash !== $this->restoreTarget($path)) throw self::conflict();
        if (isset($base['files'][$path])) {
            $this->restore($head, $path, $hash);
            return ['path'=>$path, 'removed'=>false];
        }
        if ($hash === '') throw self::conflict();
        $this->workspace->remove($path);
        return ['path'=>$path, 'removed'=>true];
    }

    public function diff(string $path, string $head, string $hash): array
    {
        $base = $this->store->baseline();
        if ($head !== $base['id']) throw self::conflict();
        // Only tracked or eligible workspace paths can be previewed.
        $old = $base['files'][$path] ?? null;
        foreach (explode('/', $path) as $part) {
            WorkspacePaths::checkName($part);
            if (!$this->eligible($part)) throw new RuntimeException('Excluded file.', 404);
        }
        try {
            $live = $this->fingerprint($path, preview:($old['size'] ?? 0) <= self::PREVIEW);
        } catch (RuntimeException $error) {
            // A tracked file replaced by a directory or symlink appears as deleted.
            if ($error->getCode() !== 404 && $error->getMessage() !== 'Symbolic links are not supported.') throw $error;
            $live = null;
        }
        if (!$old && !$live) throw new RuntimeException('Unknown file.', 404);
        if (($live['hash'] ?? '') !== $hash) throw self::conflict();
        $sizes = ['before'=>$old['size'] ?? null, 'after'=>$live['size'] ?? null];
        if (max($sizes) > self::PREVIEW) return $sizes + ['summary'=>'Text preview limit is 1 MiB per version.'];
        $previous = $old ? $this->store->preview($old) : '';
        return $this->textDiff($sizes, $previous, $live['text'] ?? '');
    }

    private function textDiff(array $sizes, string $previous, string $current): array
    {
        foreach ([$previous, $current] as $bytes) {
            if (str_contains($bytes,"\0") || !preg_match('//u',$bytes)) return $sizes + ['summary'=>'Binary or non-UTF-8 file.'];
        }
        return $sizes + compact('previous','current');
    }

    /** Checkpoint just the approved paths, without scanning unrelated staging files. */
    public function capture(array $expected, string $message): string
    {
        $base = $this->store->baseline();
        $files = $base['files'];
        $paths = [];
        foreach ($expected as $path => $sha256) {
            $path = (string)$path;
            foreach (explode('/', $path) as $part) {
                if (!$this->eligible($part)) throw self::conflict();
            }
            $current = $this->restoreTarget($path);
            if ($sha256 === null) {
                if ($current !== '') throw self::conflict();
                unset($files[$path]);
            } else {
                if ($current === '') throw self::conflict();
                $actual = $this->backend === 'Snapshots' ? $current : hash_file('sha256', $this->workspace->file($path));
                if ($actual !== $sha256) throw self::conflict();
                $files[$path] = ['hash'=>$current, 'size'=>filesize($this->workspace->file($path))];
            }
            if (($base['files'][$path]['hash'] ?? '') !== $current) $paths[$path] = true;
        }
        if (!$paths) return $base['id'];
        return $this->commit($files, $paths, $message)['id'];
    }

    public function save(string $head, array $selection, string $message): array
    {
        $base = $this->store->baseline();
        $message = trim($message);
        if ($message === '' || strlen($message) > 240 || preg_match('/[[:cntrl:]]/u',$message) !== 0) {
            throw new RuntimeException('Enter a checkpoint message of up to 240 bytes on one line.', 400);
        }
        if (!$selection || count($selection) > 10000) throw new RuntimeException('Select files to checkpoint.', 400);
        if ($head !== $base['id']) throw self::conflict();
        $files = $base['files'];
        $paths = [];
        foreach ($selection as $item) {
            $path = $item['path'] ?? null;
            $hash = $item['hash'] ?? null;
            if (!is_string($path) || !is_string($hash) || isset($paths[$path])) throw new RuntimeException('Invalid file selection.', 400);
            $paths[$path] = $hash;
        }
        $live = $this->scan($paths);
        foreach ($paths as $path => $hash) {
            if (($live[$path]['hash'] ?? '') !== $hash || ($files[$path]['hash'] ?? '') === $hash) throw self::conflict();
            if (isset($live[$path])) $files[$path] = $live[$path];
            else unset($files[$path]);
        }
        return $this->commit($files, $paths, $message);
    }

    private function commit(array $files, array $paths, string $message): array
    {
        foreach (array_keys($files) as $path) {
            while (($path = dirname((string)$path)) !== '.') {
                if (isset($files[$path])) throw new RuntimeException('Select both sides of the file and folder replacement.', 409);
            }
        }
        $stage = $this->workspace->storage->stage();
        if (!mkdir($stage,0700)) throw new RuntimeException('Cannot stage checkpoint.');
        $initializing = !is_dir($this->dir);
        try {
            if ($initializing && !mkdir($this->dir,0700)) throw new RuntimeException('Cannot create checkpoint store.');
            $id = $this->store->prepare($stage, $files, array_map('strval', array_keys($paths)), $this->open(...), $message);
            // The stage is inside private history. Count its actual bytes before publishing HEAD.
            $this->workspace->storage->reserve(256, 2);
            $this->store->publish($stage, $id);
        } catch (\Throwable $error) {
            if ($initializing && is_dir($this->dir)) Storage::discard($this->dir);
            throw $error;
        } finally {
            Storage::discard($stage);
        }
        return ['id'=>$id];
    }
}
