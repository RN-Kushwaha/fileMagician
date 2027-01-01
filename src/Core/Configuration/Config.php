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
        'FM_RELEASE_LINK', 'FM_RELEASE_KEEP', 'FM_RELEASE_EXCLUDES',
        'FM_ROOT', 'FM_STATE',
        'FM_EMAIL', 'FM_PASSWORD_HASH', 'FM_TIMEZONE',
        'FM_DATABASES', 'FM_SQLITE', 'FM_METADATA_INDEX', 'FM_PROJECTS',
        'FM_LIBRARY', 'FM_FORM_ROOT', 'FM_SAVE_MODE', 'FM_QUOTA_BYTES', 'FM_TERMINAL_URL',
    ];

    public static function get(string $key): string|false
    {
        $value = getenv($key);
        if ($value !== false) return $value;
        $ini = self::load();
        if (isset($ini[$key])) return $ini[$key];
        if ($key === 'FM_TIMEZONE') {
            $timezone = SettingsRepository::read('config.settings')['timezone'] ?? false;
            if (!is_string($timezone) && $timezone !== false) throw new RuntimeException('Invalid stored timezone.', 503);
            return $timezone;
        }
        return false;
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
