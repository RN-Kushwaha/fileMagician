<?php
declare(strict_types=1);

/**
 * Use shared workspace access for downloads and exclusive access for publication. Validate every descendant,
 * bound the inputs and publish a complete ZIP without replacing existing data.
 */
namespace FileMagician\Modules\Archives\Services;

use FileMagician\Core\Http\JsonBudget;
use FileMagician\Core\Storage\State;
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
    private ?array $inventory = null;
    private int $count = 0;
    private int $bytes = 0;

    public function __construct(private Workspace $workspace, private readonly ArchiveTransfer $transfer = new ArchiveTransfer()) {}

    public static function selection(string $name, string $selection): array
    {
        if (!class_exists(ZipArchive::class)) throw new RuntimeException('ZIP support is disabled on the server.', 415);
        if (!preg_match('/^[^.].*\.zip$/iD', $name)) throw new RuntimeException('Choose a name ending in .zip.', 400);
        // Bound the decoded array even if the request contains millions of tiny names.
        if (strlen($selection) > 8388608) {
            throw new RuntimeException('Archive selection is too large.', 413);
        }
        JsonBudget::check($selection, ArchiveTransfer::ENTRIES);
        $names = json_decode($selection, true, 3);
        if (!is_array($names) || !array_is_list($names) || !$names || count($names) > ArchiveTransfer::ENTRIES) {
            throw new RuntimeException('Select up to 5,000 items.', 400);
        }
        return $names;
    }

    public function create(string $directory, string $name, string $selection): array
    {
        $names = self::selection($name, $selection);
        $target = $this->workspace->destination($directory, $name);
        return $this->build($directory, $names, $target) + ['id'=>$this->workspace->child($directory,$name)];
    }

    /** Return the completed private ZIP as an open stream so the lock can end before delivery. */
    public function backup(): array
    {
        if (!class_exists(ZipArchive::class)) throw new RuntimeException('ZIP support is disabled on the server.', 415);
        // Serialize temporary space without blocking folder reads or exposing an
        // in-progress archive to history scans. Recover a killed download on retry.
        $lock = State::lock('download-backup.lock');
        $path = State::directory() . '/.download-backup.tmp';
        if ((is_file($path) || is_link($path)) && !unlink($path)) {
            throw new RuntimeException('Cannot clear the interrupted backup.', 507);
        }
        return $this->build('/', $this->workspace->names('/'), null, $path);
    }

    private function build(string $directory, iterable $names, ?string $target, ?string $temporary = null): array
    {
        $this->count = $this->bytes = 0;
        $this->transfer->check();
        // Measure before staging. A completed staging file would be counted twice.
        $this->workspace->storage->reserve(0, 0);
        $stage = $temporary ?? $this->workspace->storage->stage();
        $this->zip = new ZipArchive();
        if ($this->zip->open($stage, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Could not create archive.');
        }
        $closing = false;
        try {
            if (method_exists($this->zip, 'registerCancelCallback')) {
                $this->zip->registerCancelCallback($this->transfer->cancelRequested(...));
            }
            $this->walk($directory, $names, $target === null);
            $this->transfer->check();
            $closing = true;
            $closed = @$this->zip->close();
            $this->transfer->check();
            if (!$closed) throw new RuntimeException('Could not finish archive.');
            $size = filesize($stage);
            if ($size > ArchiveTransfer::ZIP_BYTES) throw new RuntimeException('ZIP exceeds the 50 MB extraction limit.', 413);
            $this->workspace->storage->reserve($size);
            if ($target === null) {
                // Pin the completed file before removing its staging name in finally.
                $stream = fopen($stage, 'rb');
                if (!$stream) throw new RuntimeException('Cannot open completed backup.');
                return ['bytes'=>$size, 'stream'=>$stream];
            }
            if (!@link($stage, $target)) throw new RuntimeException('Cannot publish ZIP. Check the name and free space.', 409);
        } finally {
            // Avoid compressing the accepted prefix in the destructor after a rejection.
            if (!$closing) $this->zip->unchangeAll();
            unset($this->zip);
            Storage::discard($stage);
        }
        return ['bytes' => $size];
    }

    public function inventory(string $directory, ?array $names): array
    {
        $this->inventory = [];
        $this->count = $this->bytes = 0;
        try {
            $this->walk($directory, $names ?? $this->workspace->names('/'), $names === null);
            return $this->inventory;
        } finally {
            $this->inventory = null;
        }
    }

    private function walk(string $directory, iterable $names, bool $backup): void
    {
        $seen = [];
        foreach ($names as $entry) {
            if (!is_string($entry) || isset($seen[$entry])) throw new RuntimeException('Invalid selection.', 400);
            if (!$backup) $seen[$entry] = true;
            $this->add($this->workspace->child($directory, $entry), $entry, $backup);
        }
        if (!$this->count) throw new RuntimeException('Could not create archive.');
    }

    public static function stamp(string $path): string
    {
        $stat = lstat($path);
        if (!$stat) throw new RuntimeException('Archive source unavailable.', 409);
        return implode(':', array_map(static fn($key) => $stat[$key], ['dev','ino','mode','size','mtime','ctime']));
    }

    private function add(string $id, string $entry, bool $backup): void
    {
        $this->transfer->check();
        if (++$this->count > ArchiveTransfer::ENTRIES) throw new RuntimeException('Too many archive entries.', 413);
        $path = $this->workspace->path($id);
        if (is_dir($path)) {
            if ($this->inventory !== null) $this->inventory[] = [$entry, null, self::stamp($path)];
            elseif (!$this->zip->addEmptyDir($entry)) throw new RuntimeException('Cannot add directory.');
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
        if ($this->bytes > ArchiveTransfer::BYTES) throw new RuntimeException('Archive inputs exceed 256 MiB.', 413);
        if ($this->inventory !== null) $this->inventory[] = [$entry, filesize($path), self::stamp($path)];
        elseif (!$this->zip->addFile($path, $entry)) throw new RuntimeException('Cannot add file.');
    }
}
