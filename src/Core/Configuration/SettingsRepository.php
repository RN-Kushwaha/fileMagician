<?php
declare(strict_types=1);

namespace FileMagician\Core\Configuration;

use FileMagician\Core\Storage\StorageManager;
use RuntimeException;

/** Installation settings and short-lived attempt windows share the same storage policy. */
final class SettingsRepository
{
    private const LIMIT = 256_000;

    public static function read(string $name): ?array
    {
        if (StorageManager::sqliteRequired() || (str_starts_with($name, 'limits.') && StorageManager::backend() === 'sqlite')) {
            $data = StorageManager::requireSystem()->value('SELECT value FROM settings WHERE name=?', [$name]);
            if ($data === false) return null;
        } else {
            $data = StorageManager::readPrivate(self::filename($name), self::LIMIT);
            if ($data === null) return null;
        }
        $value = strlen($data) <= self::LIMIT ? json_decode($data, true, 8) : null;
        if (!is_array($value)) throw new RuntimeException('Invalid private settings.', 503);
        return $value;
    }

    public static function save(string $name, array $value, ?string $mode = null): void
    {
        $data = json_encode($value, JSON_THROW_ON_ERROR);
        if (strlen($data) > self::LIMIT) throw new RuntimeException('Private settings exceed the size limit.', 413);
        // Setup publishes its marker with the account. Login attempts alone never select a store.
        if ($mode === null && !str_starts_with($name, 'limits.')) StorageManager::pinSettings();
        if (($mode ?? StorageManager::backend()) === 'sqlite') {
            StorageManager::requireSystem()->run('INSERT OR REPLACE INTO settings(name,value) VALUES(?,?)', [$name,$data]);
        } else {
            StorageManager::writePrivate(self::filename($name), $data);
        }
    }

    private static function filename(string $name): string
    {
        return match ($name) {
            'config.workspace'=>'workspace.json', 'config.projects'=>'projects.json', 'config.settings'=>'settings.json',
            'limits.login'=>'login.json', 'limits.recovery'=>'recovery-attempts.json',
            'limits.account'=>'account-attempts.json',
        };
    }
}
