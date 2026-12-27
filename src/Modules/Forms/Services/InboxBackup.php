<?php
declare(strict_types=1);

namespace FileMagician\Modules\Forms\Services;

use FileMagician\Modules\Forms\Repositories\FormEntries;
use RuntimeException;

// A versioned newline-delimited submission backup stays portable across backends.
final class InboxBackup
{
    private const MAGIC = 'filemagician-form-inbox/1';

    public static function download(FormEntries $entries): void
    {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="filemagician-form-inbox.ndjson"');
        echo self::MAGIC . "\n";
        foreach ($entries->backup() as $record) {
            echo json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
        }
    }

    public static function restore(FormEntries $entries, array $upload): array
    {
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
            throw new RuntimeException('Choose a backup file within your host’s upload limit.', 400);
        }
        $file = fopen($upload['tmp_name'], 'rb');
        if (!$file) throw new RuntimeException('Cannot read backup.', 400);
        try {
            // Verify the entire upload before saving any entries.
            $needed = [];
            $known = array_fill_keys(array_map(FormEntries::reference(...), $entries->ids()), true);
            foreach (self::records($file) as $record) {
                $id = FormEntries::reference($record['id']);
                if (!isset($known[$id])) $needed[$id] = true;
            }
            if (count($known) + count($needed) > 5000) {
                throw new RuntimeException('The restored entries would exceed the inbox limit.', 409);
            }
            rewind($file);
            return $entries->restore(self::records($file));
        } finally {
            fclose($file);
        }
    }

    private static function records($file): iterable
    {
        if (rtrim(fgets($file, 128) ?: '', "\r\n") !== self::MAGIC) {
            throw new RuntimeException('Choose a fileMagician form inbox backup.', 400);
        }
        $count = 0;
        while (($line = fgets($file, 1048577)) !== false) {
            $record = json_decode($line, true, 24);
            if (++$count > 5000 || !is_string($record['id'] ?? null) || !preg_match('/^\d{10}-[a-f0-9]{24}(?:-read)?$/D', $record['id'])
                || !FormEntries::validEntry($record['entry'] ?? null)) {
                throw new RuntimeException('Backup contains an invalid submission.', 400);
            }
            yield $record;
        }
    }
}
