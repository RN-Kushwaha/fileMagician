<?php
declare(strict_types=1);

namespace FileMagician\Mail;

use FileMagician\Pages\FormStorage;
use RuntimeException;

final class Connections
{
    public static function local(): bool
    {
        return PHP_SAPI === 'cli-server' || defined('FM_LOCAL_DEV') || defined('FM_MAIL_FORCE_CAPTURE') || getenv('FILEMAGICIAN_MAIL_MODE') === 'capture';
    }

    public static function reference(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-z][a-z0-9-]{0,39}$/D', $value) === 1;
    }

    public static function address(string $address): bool
    {
        return strlen($address) <= 254 && filter_var($address, FILTER_VALIDATE_EMAIL) !== false
            && !preg_match('/[\x00-\x20\x7f-\xff]/', $address);
    }

    private static function own(string $dir): array
    {
        return FormStorage::read($dir . '/mail-settings.state') ?? [
            'connections'=>[], 'local'=>'', 'hosted'=>'', 'captureTo'=>'', 'execution'=>'manual', 'retention'=>30, 'projectDirectory'=>'',
        ];
    }

    public static function load(string $dir): array
    {
        return self::resolve(self::own($dir));
    }

    private static function resolve(array $settings): array
    {
        $project = $settings['projectDirectory'] ?? '';
        $settings['inherited'] = [];
        $settings['siteDefaults'] = ['local'=>$settings['local'], 'hosted'=>$settings['hosted']];
        if ($project === '') return $settings;
        $shared = self::own($project);
        $settings['inherited'] = array_keys(array_diff_key($shared['connections'], $settings['connections']));
        $settings['connections'] += $shared['connections'];
        foreach (['local','hosted'] as $environment) {
            if ($settings[$environment] === '') $settings[$environment] = $shared[$environment];
        }
        return $settings;
    }

    public static function mode(?array $connection): string
    {
        if (($connection['mode'] ?? '') === 'disabled') return 'disabled';
        return self::local() ? 'capture' : ($connection['mode'] ?? 'disabled');
    }

    public static function view(array $settings): array
    {
        foreach ($settings['connections'] as &$connection) {
            $connection['hasPassword'] = ($connection['password'] ?? '') !== '';
            $connection['hasUsername'] = ($connection['username'] ?? '') !== '';
            unset($connection['password'], $connection['username']);
        }
        unset($connection);
        $settings['usesProject'] = ($settings['projectDirectory'] ?? '') !== '';
        unset($settings['projectDirectory']);
        $settings['environment'] = self::local() ? 'local' : 'hosted';
        $settings['mailAvailable'] = function_exists('mail');
        $settings['smtpAvailable'] = extension_loaded('openssl') && function_exists('stream_socket_client');
        return $settings;
    }

    public static function update(string $dir, array $input, string $project = ''): array
    {
        return FormStorage::locked($dir, 'mail.lock', static function () use ($dir, $input, $project) {
            $settings = self::own($dir);
            if (($input['action'] ?? '') === 'saveConnection') {
                $id = $input['reference'] ?? null;
                if (!self::reference($id)) throw new RuntimeException('Use a connection reference such as support-mail.', 400);
                if (!isset($settings['connections'][$id]) && count($settings['connections']) >= 30) {
                    throw new RuntimeException('This site already has 30 connections.', 409);
                }
                $settings['connections'][$id] = self::connection($input, $settings['connections'][$id] ?? []);
            } elseif (($input['action'] ?? '') === 'removeConnection') {
                $id = $input['reference'] ?? null;
                if (!self::reference($id)) throw new RuntimeException('Choose a connection.', 400);
                if (!isset($settings['connections'][$id])) {
                    throw new RuntimeException('Edit inherited connections at the project root.', 409);
                }
                unset($settings['connections'][$id]);
                foreach (['local','hosted'] as $environment) {
                    if ($settings[$environment] === $id) $settings[$environment] = '';
                }
                foreach ($settings['connections'] as &$connection) {
                    if ($connection['fallback'] === $id) $connection['fallback'] = '';
                }
                unset($connection);
            } else {
                $settings['projectDirectory'] = ($input['inheritProject'] ?? '') === '1' ? $project : '';
                $resolved = self::resolve($settings);
                foreach (['local','hosted'] as $environment) {
                    $id = self::field($input, $environment, 40);
                    if ($id !== '' && !isset($resolved['connections'][$id])) {
                        throw new RuntimeException('Choose an existing default connection.', 400);
                    }
                    $settings[$environment] = $id;
                }
                $settings['captureTo'] = self::field($input, 'captureTo', 254);
                if ($settings['captureTo'] !== '' && !self::address($settings['captureTo'])) {
                    throw new RuntimeException('Enter a valid local capture recipient.', 400);
                }
                $settings['retention'] = self::number($input, 'retention', 1, 365, 30);
                $settings['execution'] = self::choice($input, 'execution', ['manual','request','cron','worker'], 'manual');
            }
            $resolved = self::resolve($settings);
            foreach ($settings['connections'] as $id => $connection) {
                $fallback = $connection['fallback'];
                if ($fallback !== '' && ($fallback === $id || !in_array($resolved['connections'][$fallback]['mode'] ?? '', ['smtp','mail'], true))) {
                    throw new RuntimeException('Choose a different live connection for fallback.', 400);
                }
            }
            FormStorage::save($dir . '/mail-settings.state', $settings);
            return self::view($resolved);
        });
    }

    private static function connection(array $input, array $previous): array
    {
        $mode = self::choice($input, 'mode', ['disabled','capture','mail','smtp'], 'disabled');
        $name = self::field($input, 'name', 120);
        $sender = self::field($input, 'sender', 120);
        $from = self::field($input, 'from', 254);
        $replyTo = self::field($input, 'replyTo', 254);
        if ($name === '' || !self::address($from) || ($replyTo !== '' && !self::address($replyTo))) {
            throw new RuntimeException('Enter a name, a valid From address and an optional Reply-To address.', 400);
        }
        $host = strtolower(self::field($input, 'host', 253));
        $username = self::field($input, 'username', 512);
        $password = self::field($input, 'password', 2048, trim:false);
        if ($mode !== 'smtp') {
            $host = $username = $password = '';
        } else {
            if ($username === '') $username = $previous['username'] ?? '';
            if ($password === '' && ($input['clearPassword'] ?? '') !== '1') $password = $previous['password'] ?? '';
            if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host)
                || $username === '' || $password === '') {
                throw new RuntimeException('SMTP requires a DNS hostname, username and password.', 400);
            }
        }
        $port = self::number($input, 'port', 1, 65535, 587);
        $tls = self::choice($input, 'tls', ['starttls','smtps'], 'starttls');
        $timeout = self::number($input, 'timeout', 2, 30, 8);
        $daily = self::number($input, 'daily', 1, 1000, 50);
        $interval = self::number($input, 'interval', 10, 86400, 300);
        $attempts = self::number($input, 'attempts', 1, 10, 3);
        $fallback = self::field($input, 'fallback', 40);
        return compact('mode','name','sender','from','replyTo','host','username','password','port','tls',
            'timeout','daily','interval','attempts','fallback');
    }

    private static function field(array $data, string $key, int $max, bool $trim = true): string
    {
        $value = $data[$key] ?? '';
        if (!is_string($value) || strlen($value) > $max || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new RuntimeException('Invalid value for ' . $key . '.', 400);
        }
        return $trim ? trim($value) : $value;
    }

    private static function number(array $data, string $key, int $min, int $max, int $default): int
    {
        $value = filter_var($data[$key] ?? $default, FILTER_VALIDATE_INT, ['options'=>['min_range'=>$min,'max_range'=>$max]]);
        if ($value === false) throw new RuntimeException('Check the range for ' . $key . '.', 400);
        return $value;
    }

    private static function choice(array $data, string $key, array $list, string $default): string
    {
        $value = $data[$key] ?? $default;
        if (!in_array($value, $list, true)) throw new RuntimeException('Invalid option for ' . $key . '.', 400);
        return $value;
    }
}
