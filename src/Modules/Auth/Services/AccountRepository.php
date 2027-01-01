<?php
declare(strict_types=1);

namespace FileMagician\Modules\Auth\Services;

use FileMagician\Core\Storage\Database;
use FileMagician\Core\Storage\State;
use FileMagician\Core\Storage\StorageManager;
use FileMagician\Core\Storage\UserDatabase;
use RuntimeException;

final class AccountRepository
{
    private static function users(): UserDatabase
    {
        return Database::open()?->users() ?? throw new RuntimeException('Restore the private account database.', 503);
    }

    public static function read(): ?array
    {
        $mode = StorageManager::selected();
        if ($mode === 'sqlite') {
            $row = self::users()->run('SELECT email,password_hash AS hash,backup_codes FROM accounts WHERE id=1')->fetch();
            if (!$row) throw new RuntimeException('Missing account.', 503);
            $row['backupCodes'] = json_decode($row['backup_codes'], true, 3, JSON_THROW_ON_ERROR);
            return $row;
        }
        if ($mode !== null && $mode !== 'files') throw new RuntimeException('Restore server credentials.', 503);
        // A stale JSON account must not take precedence when the storage marker is lost.
        if ($mode === null && is_file(State::directory() . '/' . UserDatabase::FILE)
            && self::users()->value('SELECT 1 FROM accounts')) {
            throw new RuntimeException('Restore the private storage marker.', 503);
        }
        $data = StorageManager::readPrivate('account.json', 65536);
        if ($data === null && $mode === null) return null;
        $account = json_decode($data ?? '', true, 4);
        if (!is_array($account)) throw new RuntimeException('Invalid private account.', 503);
        return $account;
    }

    /** Never re-open setup when an existing database account has lost its marker. */
    public static function available(): bool
    {
        if (StorageManager::selected() !== null || self::read() !== null) return false;
        $dir = State::directory();
        if (is_file($dir . '/' . Database::FILE) && StorageManager::requireSystem()->value("SELECT 1 FROM settings WHERE name='storage.mode'")) {
            throw new RuntimeException('Restore the private storage marker.', 503);
        }
        return true;
    }

    public static function save(string $email, string $hash, array $backupCodes, bool $replace, ?string $mode): void
    {
        $mode ??= StorageManager::backend();
        if ($mode === 'sqlite') {
            $sql = $replace ? 'UPDATE accounts SET email=?,password_hash=?,backup_codes=? WHERE id=1'
                : 'INSERT INTO accounts(email,password_hash,backup_codes,id) VALUES(?,?,?,1)';
            if (self::users()->run($sql, [$email,$hash,json_encode($backupCodes, JSON_THROW_ON_ERROR)])->rowCount() !== 1) {
                throw new RuntimeException('Cannot save private account.', 503);
            }
        } else {
            StorageManager::writePrivate('account.json', json_encode(compact('email','hash','backupCodes'), JSON_THROW_ON_ERROR), $replace);
        }
        StorageManager::pin($mode);
    }
}
