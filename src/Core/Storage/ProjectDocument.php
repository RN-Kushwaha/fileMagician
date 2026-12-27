<?php
declare(strict_types=1);

namespace FileMagician\Core\Storage;

use FileMagician\Core\Configuration\Projects;
use RuntimeException;

/** Revision-checked private text documents keyed by account or approved project. */
abstract class ProjectDocument
{
    public const MAX_BYTES = 2097152;

    public static function scopeId(mixed $scope, string $email): string
    {
        return match ($scope) {
            'account' => 'account-' . hash('sha256', strtolower($email)),
            'project' => Projects::id() ?? throw new RuntimeException('Choose an approved project first.', 403),
            default => throw new RuntimeException('Choose account or project storage.', 400),
        };
    }

    protected static function requireActive(array $record): void
    {
        // Only repositories with tombstones need to reject deleted documents.
    }

    public static function read(string $id, bool $named = false): array
    {
        $record = self::record(self::path($id), self::MAX_BYTES);
        if ($named) static::requireActive($record);
        return $record;
    }

    public static function save(string $id, mixed $text, mixed $revision, bool $named = false): array
    {
        $label = static::LABEL;
        $limit = self::MAX_BYTES;
        if (!is_string($text) || strlen($text) > $limit || !preg_match('//u', $text)
            || str_contains($text, "\0")) {
            throw new RuntimeException($label . ' must be UTF-8 text of up to 2 MiB.', 400);
        }
        if (!is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D', $revision)) {
            throw new RuntimeException('Open the saved document before saving.', 428);
        }
        $path = self::path($id);
        $lock = State::lock(basename($path) . '.lock');
        try {
            $current = self::record($path, $limit);
            if ($named) static::requireActive($current);
            if ($current['text'] === $text) return $current;
            if (!hash_equals($current['revision'], $revision)) {
                throw new RuntimeException($label . ' changed in another tab. Download your draft or load the saved copy.', 409);
            }
            self::write($path, $text);
            return ['text'=>$text, 'revision'=>hash('sha256', $text)];
        } finally {
            fclose($lock);
        }
    }

    protected static function write(string $path, string $text): void
    {
        $stage = $path . '.' . bin2hex(random_bytes(16));
        if (!Storage::replaceStagedFile($stage, $path, $text)) {
            throw new RuntimeException('Could not save the private project document.', 503);
        }
    }

    protected static function path(string $id): string
    {
        if (!Projects::validId($id) && !preg_match('/^account-[a-f0-9]{64}$/D', $id)) {
            throw new RuntimeException('Choose an approved project first.', 403);
        }
        return State::directory() . sprintf(static::FILENAME, $id);
    }

    protected static function record(string $path, int $limit): array
    {
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Private project document storage is unavailable.', 503);
        }
        $text = file_exists($path) ? file_get_contents($path, false, null, 0, $limit + 1) : '';
        if ($text === false || strlen($text) > $limit || !preg_match('//u', $text)) {
            throw new RuntimeException('Private project document storage is unavailable.', 503);
        }
        return ['text'=>$text, 'revision'=>hash('sha256', $text)];
    }
}
