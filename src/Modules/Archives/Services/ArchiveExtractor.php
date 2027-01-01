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

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

final class ArchiveExtractor
{
    private int $remaining = ArchiveTransfer::BYTES;
    private int $created = 0;

    public function __construct(private Workspace $workspace, private readonly ArchiveTransfer $transfer = new ArchiveTransfer()) {}

    public function extract(string $directory, string $name): array
    {
        $this->transfer->check();
        $this->created = 0;
        $this->remaining = ArchiveTransfer::BYTES;
        $file = $this->workspace->file($this->workspace->child($directory, $name));
        if (filesize($file) > ArchiveTransfer::ZIP_BYTES) throw new RuntimeException('Archive exceeds 50 MB.', 413);
        try {
            match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
                'zip' => $this->zip($file, $directory),
                'tar' => $this->tar($file, $directory, pathinfo($name, PATHINFO_FILENAME)),
                'gz' => $this->write($directory, substr($name, 0, -3), gzopen($file, 'rb')),
                default => throw new RuntimeException('Unsupported archive type.', 415),
            };
            $this->transfer->check();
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
        $this->transfer->check();
        if (++$this->created > ArchiveTransfer::ENTRIES) throw new RuntimeException('Too many outputs.', 413);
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
        foreach ($this->reverseJournal($journal) as $line) {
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

    /** Keep offsets only, even for thousands of long, JSON-escaped paths. */
    private function reverseJournal(string $journal): iterable
    {
        $stream = fopen($journal, 'rb');
        if (!$stream) throw new RuntimeException('Cannot read archive recovery journal.');
        try {
            $offsets = [];
            while (!feof($stream)) {
                $offset = ftell($stream);
                $line = fgets($stream, 16385);
                if ($line === false && feof($stream)) break;
                if ($offset === false || $line === false || count($offsets) >= ArchiveTransfer::ENTRIES
                    || (!str_ends_with($line, "\n") && !feof($stream))) {
                    throw new RuntimeException('Cannot read archive recovery journal.');
                }
                $offsets[] = $offset;
            }
            while ($offsets) {
                if (fseek($stream, array_pop($offsets)) !== 0 || ($line = fgets($stream, 16385)) === false) {
                    throw new RuntimeException('Cannot read archive recovery journal.');
                }
                yield $line;
            }
        } finally {
            fclose($stream);
        }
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
        $zip = $this->transfer->openZip($file);
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $this->transfer->check();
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
        if (count($tar) > ArchiveTransfer::ENTRIES) {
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

    /** Link private, fully decoded files under the same rollback journal as synchronous extraction. */
    public function publishPrepared(string $directory, array $entries, string $work): void
    {
        $journal = $this->workspace->storage->journal();
        try {
            foreach ($entries as $index => [$name, $size]) {
                $this->transfer->check();
                $this->stageEntry($directory, $name, $size === null ? null : true, $size, "$work/entry-$index");
            }
            $this->transfer->check();
            // Moving the journal commits all entries and leaves durable evidence for a killed worker.
            if (is_file($journal) && !rename($journal, "$work/committed")) throw new RuntimeException('Archive commit failed.');
        } catch (\Throwable $error) {
            $this->rollback();
            throw $error;
        }
        $this->workspace->changed($directory);
    }

    private function stageEntry(string $directory, string $name, mixed $input, ?int $size, ?string $prepared = null): void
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
        if ($prepared !== null) {
            if (realpath($prepared) !== $prepared || !is_file($prepared) || filesize($prepared) !== $size
                || !@link($prepared, $stage)) throw new RuntimeException('Cannot publish prepared archive file.', 409);
            try {
                $this->remaining -= $size;
                $this->publish($stage, $directory, $filename);
            } finally {
                Storage::discard($stage);
            }
            return;
        }
        if (!$input || !($output = @fopen($stage, 'xb'))) {
            throw new RuntimeException('Cannot stage archive entry.', 400);
        }
        try {
            if ($size !== null) {
                $this->transfer->copy($input, $output, $size);
                $this->remaining -= $size;
            } else {
                // Gzip has no reliable uncompressed size. Keep quota checks incremental.
                while (!feof($input)) {
                    $this->transfer->check();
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
