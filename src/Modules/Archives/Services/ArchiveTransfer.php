<?php
declare(strict_types=1);

namespace FileMagician\Modules\Archives\Services;

use Closure;
use RuntimeException;
use ZipArchive;

/** Cooperative cancellation between entries, during libzip compression and on long copies. */
final class ArchiveTransfer
{
    public const ENTRIES = 5000;
    public const BYTES = 256 * 1024 * 1024;
    public const ZIP_BYTES = 50000000;
    private bool $stopped = false;

    public function __construct(private readonly ?Closure $cancelled = null) {}

    public function cancelRequested(): int
    {
        if (connection_aborted() || ($this->cancelled && ($this->cancelled)())) $this->stopped = true;
        return (int)$this->stopped;
    }

    public function check(): void
    {
        if ($this->cancelRequested()) throw new RuntimeException('Archive operation cancelled.', 409);
    }

    /** Reject large directory allocations before libzip materializes the entry list. */
    public function openZip(string $file, bool $verify = false): ZipArchive
    {
        $this->check();
        // End of central directory, maximum comment and optional ZIP64 locator.
        $length = min(filesize($file), 22 + 65535 + 20);
        $tail = file_get_contents($file, false, null, -$length, $length);
        if ($tail === false || strlen($tail) !== $length) throw new RuntimeException('Cannot read ZIP directory.', 400);
        $offset = 0;
        do {
            $end = strpos($tail, "PK\x05\x06", $offset);
            if ($end === false || $end + 22 > $length) throw new RuntimeException('Invalid ZIP file.', 400);
            $offset = $end + 4;
        } while ($end + 22 + unpack('vlength', $tail, $end + 20)['length'] !== $length);
        $directory = unpack('ventries/Vbytes', $tail, $end + 10);
        if ($end >= 20 && substr($tail, $end - 20, 4) === "PK\x06\x07") {
            $offset = unpack('Poffset', $tail, $end - 12)['offset'];
            $record = $offset < 0 || $offset > self::ZIP_BYTES ? false : file_get_contents($file, false, null, $offset, 56);
            if (!$record || strlen($record) !== 56 || !str_starts_with($record, "PK\x06\x06")) {
                throw new RuntimeException('Invalid ZIP64 directory.', 400);
            }
            $directory = unpack('Pentries/Pbytes', $record, 32);
        }
        if ($directory['entries'] < 0 || $directory['entries'] > self::ENTRIES
            || $directory['bytes'] < 0 || $directory['bytes'] > 16777216) {
            throw new RuntimeException('ZIP directory exceeds 5,000 entries or 16 MiB.', 413);
        }
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::RDONLY | ($verify ? ZipArchive::CHECKCONS : 0)) !== true) {
            throw new RuntimeException('Invalid ZIP file.', 400);
        }
        // Never rely on the untrusted directory header for the actual loop bound.
        if ($zip->numFiles > self::ENTRIES) {
            $zip->close();
            throw new RuntimeException('Too many archive entries.', 413);
        }
        return $zip;
    }

    public function copy($input, $output, int $size): void
    {
        // libzip can signal a CRC failure as a warning after returning all the bytes.
        // Treat it as a failed transfer before the caller publishes the staged file.
        do {
            $this->check();
            $last = $size < 1048576;
            $expected = $last ? $size : 1048576;
            set_error_handler(static function (): never {
                throw new RuntimeException('Archive entry could not be read or written.', 400);
            }, E_WARNING);
            try {
                // Probe one extra byte on the last pass, even for an empty entry.
                $copied = stream_copy_to_stream($input, $output, $expected + (int)$last);
                // A regular file copy may use mmap and leave the EOF indicator unset.
                if ($last && !feof($input) && fread($input, 1) !== '') {
                    throw new RuntimeException('Incomplete archive entry.', 400);
                }
            } finally {
                restore_error_handler();
            }
            if ($copied !== $expected || ($last && !feof($input))) {
                throw new RuntimeException('Incomplete archive entry.', 400);
            }
            $size -= $copied;
        } while (!$last);
    }
}
