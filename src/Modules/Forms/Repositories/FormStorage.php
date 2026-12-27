<?php
declare(strict_types=1);

namespace FileMagician\Modules\Forms\Repositories;

use RuntimeException;

// Shared verbatim by the exported receiver and the authenticated inbox.
final class FormStorage
{
    public static function directory(string $site, ?string $publicRoot = null): string
    {
        $appRoot = empty($_SERVER['DOCUMENT_ROOT']) ? false : realpath($_SERVER['DOCUMENT_ROOT']);
        $root = $publicRoot === null || $publicRoot === '' ? $appRoot : realpath($publicRoot);
        if (!$root || !str_starts_with($site . '/', $root . '/')) {
            throw new RuntimeException('Choose a deployed site under this web root.', 400);
        }
        // Add-on domains can be nested inside the main site's public folder.
        if (preg_match('~^(.+?/(?:public_html|httpdocs|htdocs))(?:/|$)~i', $root, $match)) {
            $root = $match[1];
        }
        $dir = dirname($root) . '/.filemagician-forms-' . hash('sha256', $site);
        if (dirname($root) === '/' || is_link($dir) || (file_exists($dir) && (!is_dir($dir) || (fileperms($dir) & 0077))) || ($appRoot && str_starts_with(strtolower($dir) . '/', strtolower($appRoot) . '/'))) {
            throw new RuntimeException('Private form storage is unavailable.', 503);
        }
        return $dir;
    }

    public static function locked(string $dir, string $name, callable $operation): mixed
    {
        $mask = umask(0077);
        try {
            if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
                throw new RuntimeException('Private form storage is unavailable.', 503);
            }
            if (realpath($dir) !== $dir || (fileperms($dir) & 0077) || is_link($dir . '/' . $name)) {
                throw new RuntimeException('Check private form storage permissions.', 503);
            }
            $lock = @fopen($dir . '/' . $name, 'c+');
            if (!$lock) throw new RuntimeException('Cannot open private storage lock.', 503);
            try {
                if (!flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock private storage.', 503);
                return $operation($lock);
            } finally {
                fclose($lock);
            }
        } finally {
            umask($mask);
        }
    }

    public static function read(string $path): ?array
    {
        if (is_link($path)) throw new RuntimeException('Unexpected link in private storage.', 503);
        if (!is_file($path)) return null;
        $text = @file_get_contents($path);
        if ($text === false) throw new RuntimeException('Cannot read private storage.', 503);
        return json_decode($text, true, 24, JSON_THROW_ON_ERROR);
    }

    public static function save(string $path, array $data): void
    {
        if (is_link($path)) throw new RuntimeException('Unexpected link in private storage.', 503);
        $bytes = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $tmp = tempnam(dirname($path), '.pending-');
        if (!$tmp || dirname($tmp) !== dirname($path)) {
            if ($tmp) @unlink($tmp);
            throw new RuntimeException('Cannot allocate private storage.', 503);
        }
        if (file_put_contents($tmp, $bytes) !== strlen($bytes) || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot write private storage.', 503);
        }
    }

    public static function receive(string $site, array $entry, ?array $mailIntent = null): string
    {
        $dir = self::directory($site);
        return self::locked($dir, 'limits', static function ($lock) use ($dir, $entry, $mailIntent) {
            // Keep the rate check and submission write under the same lock.
            $now = time();
            $rates = json_decode(stream_get_contents($lock), true) ?: [];
            $rates = array_filter($rates, static fn($until) => $until > $now);
            $key = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '');
            if (count($rates) >= 120 || count(array_filter(array_keys($rates), static fn($id) => str_starts_with($id, $key))) >= 8) {
                throw new RuntimeException('Please wait a minute before trying again.', 429);
            }
            $id = sprintf('%010d-', $now) . bin2hex(random_bytes(12));
            $rates[$key . $id] = $now + 60;
            $bytes = json_encode($rates, JSON_THROW_ON_ERROR);
            rewind($lock);
            if (!ftruncate($lock, 0) || fwrite($lock, $bytes) !== strlen($bytes) || !fflush($lock)) {
                throw new RuntimeException('Cannot save submission limits.', 503);
            }
            $intent = $dir . '/mail-intake-' . $id . '.intent';
            if ($mailIntent !== null) {
                try {
                    self::save($intent, $mailIntent);
                } catch (\Throwable) {
                    error_log('Mail intake intent could not be saved. Continuing with submission capture.');
                }
            }
            try {
                (new FormEntries($dir))->add($id, $entry);
            } catch (\Throwable $error) {
                if ($mailIntent !== null) @unlink($intent);
                throw $error;
            }
            return $id;
        });
    }
}
