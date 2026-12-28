<?php
declare(strict_types=1);

/**
 * Extract ZIP, TAR and gzip streams into the locked workspace. Every published entry is
 * journaled so interrupted imports can be rolled back before the next read.
 */
namespace FileMagician\Modules\Archives\Services;

use FileMagician\Core\Storage\Storage;
use FileMagician\Modules\Files\Services\Workspace;
use RuntimeException;
use ZipArchive;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

final class ArchiveExtractor
{
    private int $remaining = 256 * 1024 * 1024;
    private const ENTRY_LIMIT = 5000;
    private int $created = 0;

    public function __construct(private Workspace $workspace) {}

    public function extract(string $directory, string $name): array
    {
        $file = $this->workspace->file($this->workspace->child($directory, $name));
        if (filesize($file) > 50000000) throw new RuntimeException('Archive exceeds 50 MB.', 413);
        try {
            match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
                'zip' => $this->zip($file, $directory),
                'tar' => $this->tar($file, $directory, pathinfo($name, PATHINFO_FILENAME)),
                'gz' => $this->write($directory, substr($name, 0, -3), gzopen($file, 'rb')),
                default => throw new RuntimeException('Unsupported archive type.', 415),
            };
            $journal = $this->workspace->storage->journal();
            if (is_file($journal) && !unlink($journal)) throw new RuntimeException('Archive commit failed.');
        } catch (\Throwable $e) {
            $this->rollback();
            if ($e instanceof RuntimeException && $e->getCode() >= 400) {
                throw $e;
            }
            throw new RuntimeException('Could not extract archive.', 400, $e);
        }
        $this->workspace->changed($directory);
        return ['success' => 'extracted'];
    }

    // Record the staged inode before publishing it. A killed worker can leave a
    // journal behind. The next locked request rolls back only the recorded items.
    private function publish(string $stage, string $directory, string $name): string
    {
        if (++$this->created > self::ENTRY_LIMIT) throw new RuntimeException('Too many outputs.', 413);
        $target = $this->workspace->destination($directory, $name);
        $id = $this->workspace->child($directory, $name);
        $line = json_encode([$id, fileinode($stage)], JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents($this->workspace->storage->journal(), $line, FILE_APPEND) !== strlen($line)
            || !rename($stage, $target)) {
            throw new RuntimeException('Archive write failed.');
        }
        return $id;
    }

    /** Reverse publication order so children are removed before their newly created parent folders. */
    public function rollback(): void
    {
        $journal = $this->workspace->storage->journal();
        if (!is_file($journal)) return;
        foreach (array_reverse(file($journal, FILE_IGNORE_NEW_LINES)) as $line) {
            $record = json_decode($line, true);
            if (!$record) continue; // Incomplete last record was never published.
            [$id, $inode] = $record;
            try {
                $path = $this->workspace->path($id);
            } catch (RuntimeException $e) {
                if ($e->getCode() === 404) continue;
                throw $e;
            }
            if (fileinode($path) !== $inode || !(is_dir($path) ? rmdir($path) : unlink($path))) {
                throw new RuntimeException('Archive recovery needs administrator review.');
            }
        }
        if (!unlink($journal)) throw new RuntimeException('Could not finish archive recovery.');
    }

    private function folder(string $directory, string $name): string
    {
        $this->workspace->storage->reserve(0);
        $stage = $this->workspace->storage->stage();
        try {
            if (!mkdir($stage, 0700)) throw new RuntimeException('Cannot stage archive folder.');
            return $this->publish($stage, $directory, $name);
        } finally {
            Storage::discard($stage);
        }
    }

    private function zip(string $file, string $directory): void
    {
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Invalid ZIP file.', 400);
        }
        try {
            if ($zip->numFiles > self::ENTRY_LIMIT) {
                throw new RuntimeException('Too many archive entries.', 413);
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                if (!$entry) throw new RuntimeException('Invalid ZIP entry.', 400);
                $folder = str_ends_with($entry['name'], '/');
                $this->write($directory, $entry['name'], $folder ? null : $zip->getStreamIndex($i), $entry['size']);
            }
        } finally {
            $zip->close();
        }
    }

    private function tar(string $file, string $directory, string $folder): void
    {
        $tar = new \PharData($file);
        if (count($tar) > self::ENTRY_LIMIT) {
            throw new RuntimeException('Too many archive entries.', 413);
        }
        $destination = $this->folder($directory, $folder);
        $entries = new \RecursiveIteratorIterator($tar, \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($entries as $entry) {
            $entryName = $entries->getSubPathname();
            if ($entry->isLink()) {
                throw new RuntimeException('Unsupported link in archive.', 400);
            }
            $this->write($destination, $entryName, $entry->isDir() ? null : fopen($entry->getPathname(), 'rb'), $entry->getSize());
        }
    }

    private function write(string $directory, string $name, mixed $input, ?int $size = null): void
    {
        try {
            $this->stageEntry($directory, $name, $input, $size);
        } finally {
            if (is_resource($input)) fclose($input);
        }
    }

    private function stageEntry(string $directory, string $name, mixed $input, ?int $size): void
    {
        if (strlen($name) > 2048 || substr_count($name, '/') > 32) {
            throw new RuntimeException('Archive path limit reached.', 413);
        }
        $parts = explode('/', rtrim($name, '/'));
        $filename = $input === null ? null : array_pop($parts);
        foreach ($parts as $part) {
            $id = $this->workspace->child($directory, $part);
            $path = $this->workspace->path($directory) . DIRECTORY_SEPARATOR . $part;
            if (!is_dir($path)) {
                $this->folder($directory, $part);
            }
            $directory = $id;
        }
        if ($filename === null) {
            return;
        }
        Workspace::checkImport($filename);
        if ($size !== null && ($size < 0 || $size > $this->remaining)) {
            throw new RuntimeException('Archive exceeds 256 MiB.', 413);
        }
        $this->workspace->storage->reserve($size ?? 0);
        $stage = $this->workspace->storage->stage();
        if (!$input || !($output = @fopen($stage, 'xb'))) {
            throw new RuntimeException('Cannot stage archive entry.', 400);
        }
        try {
            if ($size !== null) {
                // Reserve declared sizes up front and detect both short and overlong streams.
                if (stream_copy_to_stream($input, $output, $size + 1) !== $size || !feof($input)) {
                    throw new RuntimeException('Incomplete archive entry.', 400);
                }
                $this->remaining -= $size;
            } else {
                // Gzip has no reliable uncompressed size. Keep quota checks incremental.
                while (!feof($input)) {
                    $chunk = fread($input, 65536);
                    if ($chunk === false || ($chunk === '' && !feof($input))) throw new RuntimeException('Read failed.', 400);
                    $bytes = strlen($chunk);
                    $this->remaining -= $bytes;
                    if ($this->remaining < 0) throw new RuntimeException('Archive exceeds 256 MiB.', 413);
                    $this->workspace->storage->reserve($bytes, 0);
                    if (fwrite($output, $chunk) !== $bytes) throw new RuntimeException('Incomplete write.');
                }
            }
            if (!fflush($output)) throw new RuntimeException('Archive write failed.');
            $this->publish($stage, $directory, $filename);
        } finally {
            fclose($output);
            Storage::discard($stage);
        }
    }
}
