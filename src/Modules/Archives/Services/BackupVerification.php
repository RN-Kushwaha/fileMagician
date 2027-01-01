<?php
declare(strict_types=1);

namespace FileMagician\Modules\Archives\Services;

use FileMagician\Core\Storage\Storage;
use FileMagician\Core\Storage\WorkspacePaths;
use FileMagician\Modules\Files\Services\Workspace;
use RuntimeException;
use ZipArchive;

/** Test a ZIP restore in a disposable private directory on the state filesystem. */
final class BackupVerification
{
    public function __construct(private readonly Workspace $workspace, private readonly ArchiveTransfer $transfer = new ArchiveTransfer()) {}

    public static function upload(array $upload): string
    {
        if (!class_exists(ZipArchive::class)) throw new RuntimeException('ZIP support is disabled on the server.',415);
        $file = $upload['tmp_name'] ?? null;
        if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file) || !is_uploaded_file($file)) {
            throw new RuntimeException('Choose a ZIP backup to verify.',400);
        }
        if (filesize($file) > ArchiveTransfer::ZIP_BYTES) throw new RuntimeException('Backup exceeds 50 MB.',413);
        return $file;
    }

    public function restore(array $upload): array
    {
        $zip = $this->transfer->openZip(self::upload($upload), verify:true);
        $directory = $this->workspace->storage->stage();
        $bytes = $files = 0;
        try {
            $this->workspace->storage->reserve(0);
            if (!mkdir($directory,0700)) throw new RuntimeException('Could not open a private test folder.');
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $this->transfer->check();
                $entry = $zip->statIndex($index);
                if (!$entry) throw new RuntimeException('Could not read backup entry.',400);
                $name = $entry['name'];
                if (strlen($name) > 2048 || substr_count($name,'/') > 30) throw new RuntimeException('Backup path limit reached.',413);
                $parts = explode('/',rtrim($name,'/'));
                foreach ($parts as $part) WorkspacePaths::checkName($part);
                if ($zip->getExternalAttributesIndex($index,$system,$attributes) && (($attributes >> 16) & 0170000) === 0120000) {
                    throw new RuntimeException('Backup contains an unsupported symbolic link.',400);
                }
                $target = $directory . '/' . implode('/',$parts);
                $folders = str_ends_with($name,'/') ? $parts : array_slice($parts,0,-1);
                $folder = $directory;
                foreach ($folders as $part) {
                    $folder .= '/' . $part;
                    if (is_dir($folder)) continue;
                    $this->workspace->storage->reserve(0);
                    if (!mkdir($folder,0700)) throw new RuntimeException('Could not restore a test folder.',400);
                }
                if (str_ends_with($name,'/')) continue;
                $size = $entry['size'];
                $bytes += $size;
                if ($size < 0 || $bytes > ArchiveTransfer::BYTES) throw new RuntimeException('Restored data exceeds 256 MiB.',413);
                $this->workspace->storage->reserve($size);
                $input = $zip->getStreamIndex($index);
                if (!$input) throw new RuntimeException('Could not read a backup entry.',400);
                try {
                    $output = @fopen($target,'xb');
                    if (!$output) throw new RuntimeException('Backup contains conflicting paths.',400);
                    try {
                        $this->transfer->copy($input, $output, $size);
                        if (!fflush($output)) throw new RuntimeException('Could not flush restored entry.', 507);
                    } finally { fclose($output); }
                } finally { fclose($input); }
                if (hash_file('crc32b',$target) !== sprintf('%08x',$entry['crc'])) {
                    throw new RuntimeException('Backup entry failed its checksum.',400);
                }
                $files++;
            }
            return ['files'=>$files,'bytes'=>$bytes];
        } finally {
            $zip->close();
            Storage::discard($directory);
        }
    }
}
