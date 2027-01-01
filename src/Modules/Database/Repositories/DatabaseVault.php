<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Repositories;

use FileMagician\Core\Storage\State;
use RuntimeException;

/** Authenticated, atomic private storage. File stems are internal constants. */
final class DatabaseVault
{
    public static function readAll(string $file): array
    {
        $directory = self::directory();
        $lock = State::lock($file . '.lock',false);
        try {
            return self::read($directory,$file);
        } finally { fclose($lock); }
    }

    public static function change(string $file, callable $transform): void
    {
        $directory = self::directory();
        $lock = State::lock($file . '.lock');
        try {
            $profiles = $transform(self::read($directory,$file));
            $keyPath = $directory . '/' . $file . '.key';
            self::requireSodium();
            $key = self::readFile($keyPath, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
            if ($key === null) {
                $key = sodium_crypto_secretbox_keygen();
                self::publish($keyPath, $key);
            }
            if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) self::unavailable();
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $encrypted = sodium_crypto_secretbox(json_encode($profiles, JSON_THROW_ON_ERROR), $nonce, $key);
            if (strlen($nonce . $encrypted)>2097152) throw new RuntimeException('Private database storage limit reached.',413);
            self::publish($directory . '/' . $file . '.enc', $nonce . $encrypted);
        } finally {
            fclose($lock);
        }
    }

    private static function read(string $directory, string $file): array
    {
        $data = self::readFile($directory . '/' . $file . '.enc', 2097152);
        if ($data === null) return [];
        self::requireSodium();
        $key = self::readFile($directory . '/' . $file . '.key', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $nonceLength = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if ($key === null || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES
            || strlen($data) < $nonceLength + SODIUM_CRYPTO_SECRETBOX_MACBYTES) self::unavailable();
        $plaintext = sodium_crypto_secretbox_open(substr($data, $nonceLength), substr($data, 0, $nonceLength), $key);
        $profiles = $plaintext === false ? null : json_decode($plaintext, true, 16);
        if (!is_array($profiles)) self::unavailable();
        return $profiles;
    }

    private static function directory(): string
    {
        try {
            $directory = State::directory();
            $workspace = realpath(State::workspace());
        } catch (RuntimeException) {
            self::unavailable();
        }
        if (!$workspace || str_starts_with(strtolower($directory . '/'), strtolower(rtrim($workspace, '/') . '/'))) {
            throw new RuntimeException('Database credentials require private state outside the managed workspace.', 503);
        }
        $mode = @fileperms($directory);
        if ($mode === false || ($mode & 0022) !== 0) self::unavailable();
        return $directory;
    }

    private static function readFile(string $path, int $limit): ?string
    {
        if (is_link($path)) self::unavailable();
        if (!file_exists($path)) return null;
        $mode = @fileperms($path);
        if (!is_file($path) || $mode === false || ($mode & 0077) !== 0) self::unavailable();
        $data = @file_get_contents($path, false, null, 0, $limit + 1);
        if ($data === false || strlen($data) > $limit) self::unavailable();
        return $data;
    }

    private static function publish(string $path, #[\SensitiveParameter] string $data): void
    {
        $stage = @tempnam(dirname($path), 'database-');
        if ($stage === false) self::unavailable();
        try {
            if (dirname($stage) !== dirname($path) || !@chmod($stage, 0600)
                || @file_put_contents($stage, $data) !== strlen($data) || !@rename($stage, $path)) self::unavailable();
        } finally {
            if (is_file($stage)) unlink($stage);
        }
    }

    private static function requireSodium(): void
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            throw new RuntimeException('Enable the PHP sodium extension to save encrypted database settings.', 503);
        }
    }

    private static function unavailable(): never
    {
        throw new RuntimeException('Private database storage is unavailable.', 503);
    }
}
