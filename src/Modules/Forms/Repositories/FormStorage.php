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

    public static function receive(string $site, array $entry, ?array $mailIntent = null): string
    {
        $dir = self::directory($site);
        $db = SiteDatabase::open($dir);
        return $db->transaction(static function () use ($db, $dir, $entry, $mailIntent) {
            $now = time();
            $sender = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '');
            $db->run('DELETE FROM submission_limits WHERE expires <= ?', [$now]);
            $rates = $db->run('SELECT count(*) AS total, sum(sender=?) AS sent FROM submission_limits', [$sender])->fetch();
            if ($rates['total'] >= 120 || $rates['sent'] >= 8) {
                throw new RuntimeException('Please wait a minute before trying again.', 429);
            }
            $id = sprintf('%010d-', $now) . bin2hex(random_bytes(12));
            $db->run('INSERT INTO submission_limits(id,sender,expires) VALUES (?,?,?)', [$id,$sender,$now + 60]);
            (new FormEntries($dir))->add($id, $entry);
            if ($mailIntent !== null) $db->put('intake', $id, $mailIntent);
            return $id;
        });
    }
}
