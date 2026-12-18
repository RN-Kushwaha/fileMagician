<?php
declare(strict_types=1);

namespace FileMagician\Server;

use RuntimeException;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    http_response_code(404);
    exit;
}

/** Manage one clearly marked section while preserving the host's configuration. */
final class IniSettings
{
    private const START = '; BEGIN fileMagician settings';
    private const END = '; END fileMagician settings';

    public static function availability(string $sapi, string $name, string $directory): ?string
    {
        if (!in_array($sapi, ['fpm-fcgi','cgi-fcgi','cgi'], true)) {
            return 'This PHP server interface does not support per-directory configuration files.';
        }
        if ($name === '' || basename($name) !== $name || $name === '.' || $name === '..') {
            return 'Per-directory configuration is disabled or the configured filename is unsupported.';
        }
        $file = $directory . '/' . $name;
        if (is_link($file) || (file_exists($file) && (!is_file($file) || !is_writable($file))) || !is_writable($directory)) {
            return 'PHP cannot safely write the per-directory configuration file. Ask your hosting provider to allow it.';
        }
        return null;
    }

    public static function read(string $file): array
    {
        if (is_link($file)) throw new RuntimeException('The configuration file is a symbolic link.');
        if (!file_exists($file)) return [];
        $content = file_get_contents($file);
        if ($content === false || strlen($content) > 1048576) throw new RuntimeException('Cannot read the configuration file.');
        [, $values] = self::parts($content);
        return $values;
    }

    private static function parts(string $content): array
    {
        preg_match_all('/^; BEGIN fileMagician settings\r?$/m', $content, $starts, PREG_OFFSET_CAPTURE);
        preg_match_all('/^; END fileMagician settings\r?$/m', $content, $ends, PREG_OFFSET_CAPTURE);
        if (count($starts[0]) !== count($ends[0]) || count($starts[0]) > 1 ||
            (count($starts[0]) && $ends[0][0][1] < $starts[0][0][1])) {
            throw new RuntimeException('The fileMagician configuration block is malformed.');
        }
        $values = [];
        if ($starts[0]) {
            $start = $starts[0][0][1];
            $end = $ends[0][0][1];
            $block = substr($content, $start + strlen(self::START), $end - $start - strlen(self::START));
            foreach (preg_split('/\r?\n/', trim($block)) as $line) {
                if ($line === '') continue;
                if (!preg_match('/^([a-zA-Z][a-zA-Z0-9_.-]*) = "([a-zA-Z0-9_ .,:\/+%=-]*)"$/D', $line, $match)) {
                    throw new RuntimeException('The fileMagician configuration block contains an unsupported entry.');
                }
                $values[$match[1]] = $match[2];
            }
            $content = substr($content, 0, $start) . substr($content, $end + strlen($ends[0][0][0]));
        }
        // INI sections alter the scope of following directives.
        if (preg_match('/^\s*\[/m', $content)) {
            throw new RuntimeException('This file contains INI sections. Edit it through your hosting panel.');
        }
        return [$content, $values];
    }

    public static function update(string $file, string $name, ?string $value, array $settings): void
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]*$/D', $name) ||
            preg_match('/pass(word|wd)?|secret|token|api[_-]?key|credential/i', $name) ||
            !isset($settings[$name]) || !($settings[$name]['access'] & (INI_USER | INI_PERDIR))) {
            throw new RuntimeException('This directive cannot be changed per directory.');
        }
        if ($value !== null && (strlen($value) > 512 || !preg_match('/^[a-zA-Z0-9_ .,:\/+%=-]*$/D', $value))) {
            throw new RuntimeException('Use a value containing letters, numbers, spaces or . , : / + % = - _.');
        }
        if (is_link($file)) throw new RuntimeException('The configuration file is a symbolic link.');
        $content = file_exists($file) ? file_get_contents($file) : '';
        if ($content === false || strlen($content) > 1048576) throw new RuntimeException('Cannot read the configuration file.');
        [$before, $values] = self::parts($content);
        if ($value === null) unset($values[$name]);
        else $values[$name] = $value;
        ksort($values);
        $text = rtrim($before, "\r\n");
        if ($values) {
            $text .= ($text === '' ? '' : "\n") . self::START . "\n";
            foreach ($values as $key=>$entry) $text .= $key . ' = "' . $entry . '"' . "\n";
            $text .= self::END;
        }
        $text .= "\n";
        $stage = tempnam(dirname($file), '.fm-ini-');
        if ($stage === false) throw new RuntimeException('Cannot stage configuration.');
        try {
            $mode = file_exists($file) ? (fileperms($file) & 0777) : 0644;
            if (file_put_contents($stage, $text) !== strlen($text) || !chmod($stage, $mode) || !rename($stage, $file)) {
                throw new RuntimeException('Cannot save configuration. Ask your hosting provider for access.');
            }
        } finally {
            if (is_file($stage)) unlink($stage);
        }
    }
}
