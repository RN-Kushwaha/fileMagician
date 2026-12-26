<?php
declare(strict_types=1);

namespace FileMagician\Pages;

use RuntimeException;

// Shared verbatim by the exported receiver and the authenticated inbox.
final class FormStorage
{
    public static function directory(string $site): string
    {
        $root = empty($_SERVER['DOCUMENT_ROOT']) ? false : realpath($_SERVER['DOCUMENT_ROOT']);
        if (!$root || !str_starts_with($site . '/', $root . '/')) {
            throw new RuntimeException('Choose a deployed site under this web root.', 400);
        }
        // Add-on domains can be nested inside the main site's public folder.
        if (preg_match('~^(.+?/(?:public_html|httpdocs|htdocs))(?:/|$)~i', $root, $match)) {
            $root = $match[1];
        }
        $dir = dirname($root) . '/.filemagician-forms-' . hash('sha256', $site);
        if (dirname($root) === '/' || is_link($dir) || (file_exists($dir) && (!is_dir($dir) || (fileperms($dir) & 0077))) || str_starts_with(strtolower($root) . '/', strtolower($dir) . '/')) {
            throw new RuntimeException('Private form storage is unavailable.', 503);
        }
        return $dir;
    }

    public static function receive(string $site, array $entry): void
    {
        $dir = self::directory($site);
        umask(0077);
        if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
            throw new RuntimeException('Private form storage is unavailable.');
        }
        if (realpath($dir) !== $dir || (fileperms($dir) & 0077) || is_link($dir . '/limits')) {
            throw new RuntimeException('Check private form storage permissions.');
        }
        $lock = fopen($dir . '/limits', 'c+');
        if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock inbox.');
        try {
            // Keep a rolling minute of counters only. Never log addresses in submissions.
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
                throw new RuntimeException('Cannot save submission limits.');
            }
            $count = 0;
            foreach (new \FilesystemIterator($dir) as $file) {
                if ($file->getExtension() === 'json' && ++$count >= 5000) throw new RuntimeException('Inbox full.');
            }
            $bytes = json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $tmp = $dir . '/' . $id . '.tmp';
            if (file_put_contents($tmp, $bytes) !== strlen($bytes) || !rename($tmp, $dir . '/' . $id . '.json')) {
                @unlink($tmp);
                throw new RuntimeException('Cannot save submission.');
            }
        } finally {
            fclose($lock);
        }
    }
}
