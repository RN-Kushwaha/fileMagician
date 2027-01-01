<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Repositories;

use FileMagician\Modules\Forms\Repositories\SiteDatabase;
use FileMagician\Modules\Mail\Providers\ProviderTransport;
use FileMagician\Modules\Mail\Providers\PublicHttps;
use RuntimeException;

final class Connections
{
    public static function local(): bool
    {
        return PHP_SAPI === 'cli-server' || defined('FM_LOCAL_DEV') || defined('FM_MAIL_FORCE_CAPTURE') || getenv('FM_MAIL_MODE') === 'capture';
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
        return SiteDatabase::open($dir)->get('settings', 'settings') ?? [
            'connections'=>[], 'formActions'=>'disabled', 'publicUrl'=>'', 'local'=>'', 'hosted'=>'', 'captureTo'=>'', 'execution'=>'manual', 'retention'=>30, 'projectDirectory'=>'',
        ];
    }

    public static function saveRetention(string $dir, int $days, int $captures, int $submissions): void
    {
        $db = SiteDatabase::open($dir);
        $db->transaction(static function () use ($db, $dir, $days, $captures, $submissions) {
            $db->put('settings', 'settings', [
                'retention'=>$days, 'captureDays'=>$captures, 'submissionDays'=>$submissions,
            ] + self::own($dir));
        });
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

    public static function requireScheduler(string $dir, array $settings, bool $live): void
    {
        $scheduler = SiteDatabase::open($dir)->get('settings', 'scheduler');
        if (!in_array($settings['execution'], ['worker','cron'], true) || ($scheduler['method'] ?? '') !== $settings['execution']
            || ($scheduler['at'] ?? 0) < time() - 3600 || ($live && empty($scheduler['live']))) {
            throw new RuntimeException('Run the configured cron or worker within the last hour using the intended delivery mode.',409);
        }
    }

    public static function liveMode(string $mode): bool
    {
        return in_array($mode, ['mail','smtp'], true) || ProviderTransport::supports($mode);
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
            $connection['hasApiToken'] = ($connection['apiToken'] ?? '') !== '';
            unset($connection['password'], $connection['username'], $connection['apiToken']);
        }
        unset($connection);
        $settings['usesProject'] = ($settings['projectDirectory'] ?? '') !== '';
        $settings['hasBrevoSecret'] = !empty($settings['brevoSecretHash']);
        $settings['hasPostmarkSecret'] = !empty($settings['postmarkSecretHash']);
        $settings['hasWebhook'] = !empty($settings['webhook']);
        unset($settings['projectDirectory'], $settings['brevoSecretHash'], $settings['postmarkSecretHash'], $settings['webhook']);
        $settings['environment'] = self::local() ? 'local' : 'hosted';
        $settings['apiAvailable'] = function_exists('curl_init');
        $settings['mailAvailable'] = function_exists('mail');
        $settings['smtpAvailable'] = extension_loaded('openssl') && function_exists('stream_socket_client');
        return $settings;
    }

    public static function update(string $dir, array $input, string $project = ''): array
    {
        return SiteDatabase::open($dir)->transaction(static function () use ($dir, $input, $project) {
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
                $settings['trashDays'] = self::number($input, 'trashDays', 0, 3650, 0);
                $settings['retention'] = self::number($input, 'retention', 1, 365, 30);
                $publicUrl = rtrim(self::field($input, 'publicUrl', 1000), '/');
                if ($publicUrl !== '') {
                    $url = parse_url($publicUrl);
                    $localUrl = Connections::local() && ($url['scheme'] ?? '') === 'http'
                        && in_array($url['host'] ?? '', ['localhost','127.0.0.1','[::1]'], true);
                    if (!filter_var($publicUrl, FILTER_VALIDATE_URL) || !$localUrl && ($url['scheme'] ?? '') !== 'https'
                        || array_intersect(['user','pass','query','fragment'], array_keys($url ?: []))) {
                        throw new RuntimeException('Enter an HTTPS site URL or a local loopback URL for capture.', 400);
                    }
                }
                $settings['publicUrl'] = $publicUrl;
                $webhook = self::field($input,'webhook',1500);
                if (($input['clearWebhook'] ?? '') === '1') unset($settings['webhook']);
                elseif ($webhook !== '') {
                    if (!PublicHttps::valid($webhook)) throw new RuntimeException('Use a public HTTPS webhook URL without a port or credentials.',400);
                    $settings['webhook'] = $webhook;
                }
                foreach (['brevo','postmark'] as $provider) {
                    $secret = self::field($input,$provider . 'Secret',128,trim:false);
                    $key = $provider . 'SecretHash';
                    if (($input['clear' . ucfirst($provider) . 'Secret'] ?? '') === '1') {
                        unset($settings[$key]);
                    } elseif ($secret !== '') {
                        if (!preg_match('/^[a-zA-Z0-9_-]{32,128}$/D',$secret)) {
                            throw new RuntimeException('Use a random webhook password of 32–128 letters, digits, dashes or underscores.',400);
                        }
                        $settings[$key] = hash('sha256', $secret);
                    }
                }
                $settings['formActions'] = self::choice($input, 'formActions', ['disabled','capture','live'], 'disabled');
                $settings['execution'] = self::choice($input, 'execution', ['manual','request','cron','worker'], 'manual');
            }
            $resolved = self::resolve($settings);
            foreach ($settings['connections'] as $id => $connection) {
                $fallback = $connection['fallback'];
                if ($fallback !== '' && ($fallback === $id || !self::liveMode($resolved['connections'][$fallback]['mode'] ?? ''))) {
                    throw new RuntimeException('Choose a different live connection for fallback.', 400);
                }
            }
            SiteDatabase::open($dir)->put('settings', 'settings', $settings);
            return self::view($resolved);
        });
    }

    private static function connection(array $input, array $previous): array
    {
        $mode = self::choice($input, 'mode', ['disabled','capture','mail','smtp','brevo','postmark'], 'disabled');
        $name = self::field($input, 'name', 120);
        $sender = self::field($input, 'sender', 120);
        $from = self::field($input, 'from', 254);
        $replyTo = self::field($input, 'replyTo', 254);
        if ($name === '' || !self::address($from) || ($replyTo !== '' && !self::address($replyTo))) {
            throw new RuntimeException('Enter a name, a valid From address and an optional Reply-To address.', 400);
        }
        $apiToken = '';
        if (ProviderTransport::supports($mode)) {
            $apiToken = self::field($input, 'apiToken', 1024);
            if ($apiToken === '' && ($previous['mode'] ?? '') === $mode) $apiToken = $previous['apiToken'] ?? '';
            if ($apiToken === '' || preg_match('/[^a-zA-Z0-9._-]/', $apiToken)) {
                throw new RuntimeException('Enter a valid provider API token.', 400);
            }
        }
        $host = strtolower(self::field($input, 'host', 253));
        $username = self::field($input, 'username', 512);
        $password = self::field($input, 'password', 2048, trim:false);
        if ($mode !== 'smtp') {
            $host = $username = $password = '';
        } else {
            if ($host !== ($previous['host'] ?? '') || (int)($input['port'] ?? 587) !== ($previous['port'] ?? 587)
                || ($input['tls'] ?? 'starttls') !== ($previous['tls'] ?? 'starttls')) $previous = [];
            if ($username === '') $username = $previous['username'] ?? '';
            if ($password === '' && ($input['clearPassword'] ?? '') !== '1' && $username === ($previous['username'] ?? '')) $password = $previous['password'] ?? '';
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
            'timeout','daily','interval','attempts','fallback','apiToken');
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
