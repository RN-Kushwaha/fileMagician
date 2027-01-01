<?php
declare(strict_types=1);

namespace FileMagician\Modules\SourceControl\Services;

use RuntimeException;

/** Immutable manifests refer to immutable chunks. HEAD is the only mutable record. */
final class Snapshots
{
    public const CHUNK = 262144;
    private array $manifest;

    public function __construct(private string $dir)
    {
        $this->manifest = ['id'=>'', 'message'=>'', 'files'=>[]];
        if (is_file($dir . '/HEAD')) {
            $id = trim(file_get_contents($dir . '/HEAD'));
            $this->manifest = $this->readManifest($id);
        }
    }

    public function baseline(): array
    {
        return $this->manifest;
    }

    private function readManifest(string $id): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new RuntimeException('Invalid checkpoint data.');
        $manifest = json_decode(file_get_contents($this->dir . '/' . $id . '.json'), true, flags: JSON_THROW_ON_ERROR);
        if ($manifest['id'] !== $id) throw new RuntimeException('Invalid checkpoint data.');
        return $manifest;
    }

    public function checkpoint(string $id): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new RuntimeException('Unknown checkpoint.', 404);
        $record = $this->manifest;
        $seen = [];
        while ($record['id'] !== '') {
            if ($record['id'] === $id) return $record;
            if ($record['parent'] === '') break;
            if (isset($seen[$record['id']])) throw new RuntimeException('Invalid checkpoint chain.');
            $seen[$record['id']] = true;
            $record = $this->readManifest($record['parent']);
        }
        throw new RuntimeException('Unknown checkpoint.', 404);
    }

    public function history(string $cursor): array
    {
        $record = $cursor === '' ? $this->manifest : $this->checkpoint($cursor);
        $rows = [];
        $next = '';
        while ($record['id'] !== '') {
            $rows[] = ['id'=>$record['id'], 'at'=>$record['at'], 'message'=>$record['message']];
            $next = $record['parent'];
            if ($next === '' || count($rows) === 20) break;
            $record = $this->readManifest($next);
        }
        return compact('rows','next');
    }

    private function chunks(array $file): iterable
    {
        foreach ($file['chunks'] as $id) {
            if (!preg_match('/^[a-f0-9]{64}$/D', $id)) throw new RuntimeException('Invalid checkpoint chunk.');
            $chunk = file_get_contents($this->dir . '/' . $id);
            if ($chunk === false || hash('sha256', $chunk) !== $id) throw new RuntimeException('Invalid checkpoint data.');
            yield $chunk;
        }
    }

    public function preview(array $file): string
    {
        $text = '';
        foreach ($this->chunks($file) as $chunk) $text .= $chunk;
        return $text;
    }

    public function export(array $file, $stream): void
    {
        foreach ($this->chunks($file) as $chunk) {
            if (fwrite($stream, $chunk) !== strlen($chunk)) throw new RuntimeException('Incomplete restore.');
        }
    }

    public function prepare(string $stage, array $files, array $selected, callable $open, string $message): string
    {
        foreach ($selected as $path) {
            if (!isset($files[$path])) continue;
            $stream = $open($path);
            // For a single chunk its content ID is already the whole-file digest.
            $size = $files[$path]['size'];
            $digest = $size > self::CHUNK ? hash_init('sha256') : null;
            $read = 0;
            $chunks = [];
            try {
                while (!feof($stream)) {
                    $bytes = fread($stream, self::CHUNK);
                    if ($bytes === false) throw new RuntimeException('Could not read file.');
                    if ($bytes === '') break;
                    $read += strlen($bytes);
                    if ($read > $size || (!$digest && $read !== $size)) throw Checkpoints::conflict();
                    if ($digest) hash_update($digest, $bytes);
                    $id = hash('sha256', $bytes);
                    $chunks[] = $id;
                    if (!is_file($this->dir . '/' . $id) && !is_file("$stage/$id")) {
                        self::write("$stage/$id", $bytes);
                    }
                }
            } finally {
                fclose($stream);
            }
            $actual = $digest ? hash_final($digest) : ($chunks[0] ?? hash('sha256', ''));
            if ($read !== $size || $actual !== $files[$path]['hash']) throw Checkpoints::conflict();
            $files[$path]['chunks'] = $chunks;
        }
        $id = bin2hex(random_bytes(16));
        $manifest = compact('id', 'message', 'files') + ['parent'=>$this->manifest['id'], 'at'=>time()];
        self::write("$stage/$id.json", json_encode($manifest, JSON_THROW_ON_ERROR));
        self::write("$stage/HEAD", $id);
        return $id;
    }

    public static function write(string $path, string $bytes): void
    {
        if (file_put_contents($path, $bytes) !== strlen($bytes)) throw new RuntimeException('Could not write checkpoint.');
    }

    public function publish(string $stage, string $id): void
    {
        foreach (new \FilesystemIterator($stage) as $entry) {
            if ($entry->getFilename() !== 'HEAD' && !rename($entry->getPathname(), $this->dir . '/' . $entry->getFilename())) {
                throw new RuntimeException('Could not publish checkpoint data.');
            }
        }
        if (!rename("$stage/HEAD", $this->dir . '/HEAD')) throw new RuntimeException('Could not publish checkpoint.');
    }
}
