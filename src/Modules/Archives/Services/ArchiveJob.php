<?php
declare(strict_types=1);

namespace FileMagician\Modules\Archives\Services;

use FileMagician\Core\Jobs\JobBatch;
use FileMagician\Core\Storage\Storage;
use FileMagician\Core\Storage\WorkspacePaths;
use FileMagician\Modules\Activity\Services\Activity;
use FileMagician\Modules\Files\Services\Workspace;
use RuntimeException;
use ZipArchive;

/** Private batches never expose an unfinished archive or a partially extracted directory. */
final class ArchiveJob
{
    private array $input;
    private ArchiveTransfer $transfer;
    private string $work;

    public function __construct(private Workspace $fs, private JobBatch $batch)
    {
        $this->work = $batch->dir;
        $this->input = $batch->read('input');
        $this->transfer = new ArchiveTransfer(static fn() => $batch->cancelled() || $batch->expired());
    }

    public static function fields(string $kind, array $fields): array
    {
        if ($kind === 'backup' || $kind === 'verify') return ['directory'=>'/'];
        $directory = $fields['directory'] ?? '/';
        $name = $fields[$kind === 'compress' ? 'text' : 'id'] ?? null;
        if (!in_array($kind, ['compress','extract'], true) || !is_string($directory) || strlen($directory) > 2048
            || !is_string($name)) throw new RuntimeException('Invalid archive job.', 400);
        WorkspacePaths::checkName($name);
        if ($kind === 'extract') return compact('directory','name');
        $names = ZipCreator::selection($name, is_string($fields['names'] ?? null) ? $fields['names'] : '');
        foreach ($names as $item) {
            if (!is_string($item)) throw new RuntimeException('Invalid selection.', 400);
            WorkspacePaths::checkName($item);
        }
        return compact('directory','name','names');
    }

    private function source(): string
    {
        return $this->fs->file($this->fs->child($this->input['directory'], $this->input['name']));
    }

    private function zipResult(string $file): array
    {
        return ['id'=>$this->fs->child($this->input['directory'], $this->input['name']), 'bytes'=>filesize($file)];
    }

    /** A crash after publication must never cause another attempt to replace a live file. */
    public function committed(): ?array
    {
        $job = $this->batch->state;
        if ($job['phase'] !== 'publish') return null;
        if ($job['kind'] === 'extract' && is_file("$this->work/committed")) return ['success'=>'extracted'];
        if ($job['kind'] === 'backup' && is_file("$this->work/backup.zip")) {
            return ['bytes'=>filesize("$this->work/backup.zip")];
        }
        if ($job['kind'] === 'compress') {
            $target = $this->fs->path($this->input['directory']) . '/' . $this->input['name'];
            $file = "$this->work/part-" . $job['part'];
            if (is_file($file) && !is_link($target) && is_file($target) && fileinode($file) === fileinode($target)
                && stat($file)['dev'] === stat($target)['dev']) {
                return $this->zipResult($file);
            }
        }
        return null;
    }

    public function advance(): ?array
    {
        $job = &$this->batch->state;
        if (in_array($job['kind'], ['compress','backup'], true)) return $this->build($job['kind'] === 'backup');
        if ($job['phase'] === 'prepare') return $this->prepareRead($job['kind'] === 'verify');
        $entries = $this->batch->read('entries');
        if ($job['phase'] === 'publish') {
            $source = $this->source();
            if (filesize($source) > ArchiveTransfer::ZIP_BYTES || hash_file('sha256', $source) !== $job['digest']) {
                throw new RuntimeException('Archive changed.', 409);
            }
            $directory = $this->input['directory'];
            if ($job['format'] === 'tar') $this->fs->destination($directory, pathinfo($this->input['name'], PATHINFO_FILENAME), false);
            (new ArchiveExtractor($this->fs, $this->transfer))->publishPrepared($directory, $entries, $this->work);
            (new Activity($this->fs))->track('extract', $this->fs->child($directory, $this->input['name']));
            return ['success'=>'extracted'];
        }
        return $this->decode($entries);
    }

    private function build(bool $backup): ?array
    {
        $job = &$this->batch->state;
        $dir = $this->input['directory'];
        if ($job['phase'] === 'prepare') {
            if (!class_exists(ZipArchive::class)) throw new RuntimeException('ZIP support is unavailable.', 415);
            if (!$backup) $this->fs->destination($dir, $this->input['name']);
            $this->fs->storage->reserve(0, 0);
            $entries = (new ZipCreator($this->fs, $this->transfer))->inventory($dir, $this->input['names'] ?? null);
            $this->batch->write('entries', $entries);
            $this->batch->phase('compress', count($entries));
            $job['part'] = 0;
            return null;
        }
        $previous = "$this->work/part-" . $job['part'];
        if ($job['phase'] === 'publish') {
            if (!$backup && is_file("$this->work/publishing")) {
                throw new RuntimeException('ZIP publication was interrupted. Check the destination before trying again.', 409);
            }
            // Recheck every source under the publication lock, including files
            // processed by earlier workers before an external edit or chmod.
            foreach ($this->batch->read('entries') as [$entry, , $stamp]) {
                $this->batch->check();
                $this->checkedPath($dir, $entry, $stamp);
            }
            if ($backup) {
                $bytes = filesize($previous);
                $this->fs->storage->reserve($bytes);
                $this->batch->check();
                if (!@link($previous, "$this->work/backup.zip")) throw new RuntimeException('Cannot finish backup.', 507);
                return compact('bytes');
            }
            $result = $this->zipResult($previous);
            $this->fs->storage->reserve($result['bytes']);
            $target = $this->fs->destination($dir, $this->input['name']);
            $this->batch->check();
            // The target might be removed or renamed between a committed link and
            // recovery. Persist intent first so an ambiguous write is never replayed.
            $this->batch->write('publishing',[]);
            if (!@link($previous, $target)) throw new RuntimeException('Cannot publish ZIP without overwriting files.', 409);
            $this->fs->changed($dir);
            (new Activity($this->fs))->track('compress', $result['id']);
            return $result;
        }
        // Double buffer the central directory. On restart only the persisted part is authoritative.
        $entries = $this->batch->read('entries');
        $part = 1 - $job['part'];
        $next = "$this->work/part-$part";
        Storage::discard($next);
        if ($job['done'] && !copy($previous, $next)) throw new RuntimeException('Cannot stage ZIP.', 507);
        $zip = new ZipArchive();
        if ($zip->open($next, ZipArchive::CREATE) !== true || $zip->numFiles !== $job['done']) {
            throw new RuntimeException('Incomplete private ZIP.', 409);
        }
        try {
            if (method_exists($zip, 'registerCancelCallback')) $zip->registerCancelCallback($this->transfer->cancelRequested(...));
            while ($job['done'] < $job['total']) {
                [$entry, $size, $stamp] = $entries[$job['done']];
                if (!$this->batch->take($size ?? 0)) break;
                $path = $this->checkedPath($dir, $entry, $stamp);
                if (!($size === null ? $zip->addEmptyDir($entry) : $zip->addFile($path, $entry))) {
                    throw new RuntimeException('Cannot add archive entry.', 409);
                }
                ++$job['done'];
            }
        } catch (\Throwable $error) {
            $zip->unchangeAll();
            throw $error;
        }
        $closed = @$zip->close();
        $this->batch->check();
        if (!$closed) throw new RuntimeException('Cannot finish ZIP.', 507);
        clearstatcache(true, $next);
        $bytes = filesize($next);
        if ($bytes > ArchiveTransfer::ZIP_BYTES) throw new RuntimeException('ZIP exceeds 50 MB.', 413);
        $job['part'] = $part;
        if ($job['done'] !== $job['total']) return null;
        $this->batch->phase('publish', 1);
        return null;
    }

    private function checkedPath(string $directory, string $entry, string $stamp): string
    {
        $path = $this->fs->path(trim($directory, '/') === '' ? $entry : "$directory/$entry");
        if (ZipCreator::stamp($path) !== $stamp || !is_readable($path)) throw new RuntimeException('Archive input changed.', 409);
        return $path;
    }

    private function prepareRead(bool $verify): ?array
    {
        $job = &$this->batch->state;
        $format = $verify ? 'zip' : strtolower(pathinfo($this->input['name'], PATHINFO_EXTENSION));
        if (!in_array($format, ['zip','tar','gz'], true)) throw new RuntimeException('Unsupported archive type.', 415);
        $file = "$this->work/input.$format";
        if (!$verify) {
            $source = $this->source();
            $size = filesize($source);
            if ($size > ArchiveTransfer::ZIP_BYTES) throw new RuntimeException('Archive exceeds 50 MB.', 413);
            $in = fopen($source, 'rb');
            $out = fopen($file, 'wb');
            try { $this->transfer->copy($in, $out, $size); }
            finally { fclose($in); fclose($out); }
            $job['digest'] = hash_file('sha256', $file);
        }
        $entries = [];
        $bytes = $paths = $files = 0;
        $seen = [];
        $append = function (string $name, ?int $size, ?int $crc = null, ?string $member = null) use (
            &$entries, &$bytes, &$paths, &$files, &$seen, $verify
        ) {
            $this->batch->check();
            $name = rtrim($name, '/');
            $paths += strlen($name);
            if (strlen($name) > 2048 || substr_count($name, '/') > ($verify ? 30 : 31)
                || $paths > 4194304 || count($entries) >= ArchiveTransfer::ENTRIES) {
                throw new RuntimeException('Archive entry or path limit reached.', 413);
            }
            $prefix = '';
            foreach (explode('/', $name) as $part) {
                WorkspacePaths::checkName($part);
                $prefix .= ($prefix === '' ? '' : '/') . $part;
                if (isset($seen[$prefix]) && ($seen[$prefix] || ($prefix === $name && $size !== null))) {
                    throw new RuntimeException('Conflicting archive paths.', 409);
                }
                $seen[$prefix] = $prefix === $name && $size !== null;
                if (count($seen) > ArchiveTransfer::ENTRIES) throw new RuntimeException('Too many outputs.', 413);
            }
            if ($size !== null) {
                if (!$verify) Workspace::checkImport($part);
                if ($size < 0 || $size > ArchiveTransfer::BYTES - $bytes) throw new RuntimeException('Archive exceeds 256 MiB.', 413);
                ++$files;
                $bytes += $size;
            }
            $entries[] = [$name,$size,$crc,$member];
        };
        if ($format === 'zip') {
            $zip = $this->transfer->openZip($file, $verify);
            try {
                for ($i = 0; $i < $zip->numFiles; ++$i) {
                    $entry = $zip->statIndex($i);
                    if (!$entry || ($zip->getExternalAttributesIndex($i, $system, $attr) && (($attr >> 16) & 0170000) === 0120000)) {
                        throw new RuntimeException('Unsupported ZIP entry.', 400);
                    }
                    $append($entry['name'], str_ends_with($entry['name'], '/') ? null : $entry['size'], $entry['crc']);
                }
            } finally { $zip->close(); }
        } elseif ($format === 'tar') {
            $prefix = pathinfo($this->input['name'], PATHINFO_FILENAME);
            $this->fs->destination($this->input['directory'], $prefix);
            $append($prefix, null);
            $tar = new \PharData($file);
            $items = new \RecursiveIteratorIterator($tar, \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($items as $entry) {
                if ($entry->isLink()) throw new RuntimeException('Unsupported link in archive.', 400);
                $member = $items->getSubPathname();
                $append("$prefix/$member", $entry->isDir() ? null : $entry->getSize(), null, $member);
            }
        } else {
            $append(substr($this->input['name'], 0, -3), 0);
        }
        $this->fs->storage->reserve($bytes, count($seen));
        $this->batch->write('entries', $entries);
        $job += compact('format','files','bytes');
        $this->batch->phase($verify ? 'verify' : 'extract', count($entries));
        return null;
    }

    private function decode(array $entries): ?array
    {
        $job = &$this->batch->state;
        $file = "$this->work/input." . $job['format'];
        $zip = $job['format'] === 'zip' ? $this->transfer->openZip($file) : null;
        try {
            while ($job['done'] < $job['total']) {
                $i = $job['done'];
                [$name, $size, $crc, $member] = $entries[$i];
                if (!$this->batch->take($size ?? 0)) break;
                if ($size !== null) {
                    $input = match ($job['format']) {
                        'zip'=>$zip->getStreamIndex($i), 'gz'=>gzopen($file, 'rb'),
                        'tar'=>fopen("phar://$file/$member", 'rb'),
                    };
                    $target = "$this->work/entry-$i";
                    if (!$input || !($out = fopen($target, 'wb'))) throw new RuntimeException('Cannot restore archive entry.', 400);
                    try {
                        if ($job['format'] === 'gz') {
                            $size = 0;
                            while (!feof($input)) {
                                $this->batch->check();
                                $chunk = fread($input, 65536);
                                if ($chunk === false || ($chunk === '' && !feof($input))) throw new RuntimeException('Invalid gzip stream.', 400);
                                $size += strlen($chunk);
                                if ($size > ArchiveTransfer::BYTES) throw new RuntimeException('Archive exceeds 256 MiB.', 413);
                                $this->fs->storage->reserve(strlen($chunk), 0);
                                if (fwrite($out, $chunk) !== strlen($chunk)) throw new RuntimeException('Incomplete write.', 507);
                            }
                            $entries[$i][1] = $size;
                            $this->batch->write('entries', $entries);
                        } else {
                            $this->transfer->copy($input, $out, $size);
                        }
                        if (!fflush($out)) throw new RuntimeException('Cannot flush restored file.', 507);
                    } finally { fclose($input); fclose($out); }
                    if ($crc !== null && hash_file('crc32b', $target) !== sprintf('%08x', $crc)) {
                        throw new RuntimeException('Backup entry failed its checksum.', 400);
                    }
                }
                ++$job['done'];
            }
        } finally { $zip?->close(); }
        if ($job['done'] < $job['total']) return null;
        if ($job['kind'] === 'verify') return ['files'=>$job['files'], 'bytes'=>$job['bytes']];
        $this->batch->phase('publish', 1);
        return null;
    }
}
