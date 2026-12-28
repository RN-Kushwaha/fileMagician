<?php
declare(strict_types=1);

/**
 * Build an archive under the workspace write lock. Validate every descendant,
 * bound the inputs and publish a complete ZIP without replacing existing data.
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

final class ZipCreator
{
    private ZipArchive $zip;
    private int $count = 0;
    private int $bytes = 0;

    public function __construct(private Workspace $workspace) {}

    public function create(string $directory, string $name, string $selection): array
    {
        if (!class_exists(ZipArchive::class)) throw new RuntimeException('ZIP support is disabled on the server.', 415);
        if (!preg_match('/^[^.].*\.zip$/iD', $name)) throw new RuntimeException('Choose a name ending in .zip.', 400);
        $names = json_decode($selection, true, 3);
        if (!is_array($names) || !array_is_list($names) || !$names || count($names) > 5000) {
            throw new RuntimeException('Select up to 5,000 items.', 400);
        }
        $target = $this->workspace->destination($directory, $name);
        return $this->build($directory, $names, $target) + ['id'=>$this->workspace->child($directory,$name)];
    }

    public function downloadBackup(): void
    {
        if (!class_exists(ZipArchive::class)) throw new RuntimeException('ZIP support is disabled on the server.', 415);
        $names = $this->workspace->names('/');
        $this->build('/', $names, null);
    }

    private function build(string $directory, iterable $names, ?string $target): array
    {
        // Measure before staging. A completed staging file would be counted twice.
        $this->workspace->storage->reserve(0, 0);
        $stage = $this->workspace->storage->stage();
        $this->zip = new ZipArchive();
        if ($this->zip->open($stage, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Could not create archive.');
        }
        try {
            $seen = [];
            foreach ($names as $entry) {
                if (!is_string($entry) || isset($seen[$entry])) throw new RuntimeException('Invalid selection.', 400);
                if ($target !== null) $seen[$entry] = true;
                $this->add($this->workspace->child($directory, $entry), $entry, $target === null);
            }
            if (!$this->count) throw new RuntimeException('Could not create archive.');
            if (!$this->zip->close()) throw new RuntimeException('Could not finish archive.');
            $size = filesize($stage);
            if ($size > 50000000) throw new RuntimeException('ZIP exceeds the 50 MB extraction limit.', 413);
            $this->workspace->storage->reserve($size);
            if ($target === null) {
                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="filemagician-backup-' . gmdate('Ymd-His') . '.zip"');
                header('Content-Length: ' . $size);
                readfile($stage);
            } elseif (!@link($stage, $target)) throw new RuntimeException('Cannot publish ZIP. Check the name and free space.', 409);
        } finally {
            unset($this->zip);
            Storage::discard($stage);
        }
        return ['bytes' => $size];
    }

    private function add(string $id, string $entry, bool $backup): void
    {
        if (++$this->count > 5000) throw new RuntimeException('Too many archive entries.', 413);
        $path = $this->workspace->path($id);
        if (is_dir($path)) {
            if (!$this->zip->addEmptyDir($entry)) throw new RuntimeException('Cannot add directory.');
            // Backups omit protected entries. A selected directory must fail on any unsafe child.
            $names = $backup ? $this->workspace->names($id) : new \FilesystemIterator($path,
                \FilesystemIterator::CURRENT_AS_PATHNAME | \FilesystemIterator::SKIP_DOTS);
            foreach ($names as $name) {
                if (!$backup) $name = basename($name);
                $this->add($this->workspace->child($id, $name), $entry . '/' . $name, $backup);
            }
            return;
        }
        if (!is_file($path)) throw new RuntimeException('Unsupported file.', 415);
        $this->bytes += filesize($path);
        if ($this->bytes > 256 * 1024 * 1024) throw new RuntimeException('Archive inputs exceed 256 MiB.', 413);
        if (!$this->zip->addFile($path, $entry)) throw new RuntimeException('Cannot add file.');
    }
}
