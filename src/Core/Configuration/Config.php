<?php
declare(strict_types=1);

namespace FileMagician\Core\Configuration;

use FileMagician\Core\Storage\State;
use RuntimeException;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

final class Config
{
    private const KEYS = [
        'FILEMAGICIAN_RELEASE_LINK', 'FILEMAGICIAN_RELEASE_KEEP', 'FILEMAGICIAN_RELEASE_EXCLUDES',
        'FILEMAGICIAN_ROOT', 'FILEMAGICIAN_STATE',
        'FILEMAGICIAN_EMAIL', 'FILEMAGICIAN_PASSWORD_HASH', 'FILEMAGICIAN_TIMEZONE',
        'FILEMAGICIAN_DATABASES', 'FILEMAGICIAN_SQLITE', 'FILEMAGICIAN_PROJECTS',
        'FILEMAGICIAN_LIBRARY', 'FILEMAGICIAN_FORM_ROOT', 'FILEMAGICIAN_SAVE_MODE', 'FILEMAGICIAN_QUOTA_BYTES', 'FILEMAGICIAN_TERMINAL_URL',
    ];

    public static function get(string $key): string|false
    {
        $value = getenv($key);
        return $value === false ? (self::load()[$key] ?? false) : $value;
    }

    public static function load(): array
    {
        static $values;
        if ($values !== null) return $values;
        $path = State::configPath();
        if ($path === null || @lstat($path) === false) return $values = [];

        $resolved = realpath($path);
        if ($resolved !== $path || !is_file($resolved)) {
            throw new RuntimeException('Invalid private fileMagician configuration path.');
        }
        State::assertPrivate($resolved);
        $parsed = @parse_ini_file($resolved, false, INI_SCANNER_RAW);
        if ($parsed === false) throw new RuntimeException('Cannot read private fileMagician configuration.');
        foreach ($parsed as $key => $value) {
            if (!in_array($key, self::KEYS, true) || !is_string($value)) {
                throw new RuntimeException('Invalid private fileMagician configuration setting.');
            }
        }
        return $values = $parsed;
    }
}
