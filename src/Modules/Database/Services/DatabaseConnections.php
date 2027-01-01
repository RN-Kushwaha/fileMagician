<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use FileMagician\Core\Configuration\Config;
use PDO;
use RuntimeException;

final class DatabaseConnections
{
    /** @return class-string<DatabaseAdapter> */
    private static function adapter(#[\SensitiveParameter] array $profile): string
    {
        return match ($profile['driver'] ?? 'mysql') {
            'mysql', 'mariadb' => MySqlBrowser::class,
            'pgsql', 'postgres', 'postgresql' => PostgresBrowser::class,
            'sqlite' => SqliteBrowser::class,
            default => throw new RuntimeException('Choose a supported database engine.', 400),
        };
    }

    public static function profile(#[\SensitiveParameter] array $input, bool $environment = false): array
    {
        return self::adapter($input)::profile($input, $environment);
    }

    public static function browse(#[\SensitiveParameter] array $profile, string $operation, array $input = []): array
    {
        $adapter = self::adapter($profile);
        $driver = $profile['driver'] ?? 'mysql';
        if (!class_exists(PDO::class) || !in_array($driver, PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException("Enable the pdo_$driver PHP extension to browse this database.", 503);
        }
        if ($operation==='query') {
            $input['allowAnalyze'] = !empty($profile['allowAnalyze']);
            if (($input['actual'] ?? '')==='1' && (!$input['allowAnalyze'] || ($input['explain'] ?? '')!=='1')) {
                throw new RuntimeException('Actual plans require an administrator-enabled profile and a supported SELECT.',403);
            }
        }
        return $adapter::browse($profile, $operation, $input);
    }

    public static function profiles(): array
    {
        $setting = Config::get('FM_DATABASES');
        if ($setting === false || trim($setting) === '') return [];
        $profiles = json_decode($setting, true, 16);
        $error = new RuntimeException('Check the server’s FM_DATABASES configuration.', 503);
        if (!is_array($profiles) || !array_is_list($profiles) || count($profiles) > 32) throw $error;
        $connections = [];
        foreach ($profiles as $index => $profile) {
            if (!is_array($profile)) throw $error;
            try {
                $normalized = self::profile($profile,true);
                if (($profile['manageAccess'] ?? false)===true && ($normalized['driver'] ?? '')!=='sqlite') {
                    $normalized['manageAccess'] = true;
                    $unlock = $profile['unlockLogins'] ?? [];
                    if (!is_array($unlock) || !array_is_list($unlock) || count($unlock)>100) throw $error;
                    foreach ($unlock as $login) {
                        if (!is_string($login) || !preg_match('/^[a-zA-Z0-9_.-]+(?:@[a-zA-Z0-9_.-]+)?$/D',$login)) throw $error;
                    }
                    $normalized['unlockLogins'] = $unlock;
                }
                if (($normalized['driver'] ?? '')==='sqlite' && is_string($profile['phpCli'] ?? null) && function_exists('proc_open')
                    && str_starts_with($profile['phpCli'],'/') && preg_match('/^php(?:[0-9.]+)?$/D',basename($profile['phpCli']))
                    && is_file($profile['phpCli']) && is_executable($profile['phpCli'])) {
                    $normalized['phpCli'] = $profile['phpCli'];
                    $normalized['isolatedReads'] = true;
                }
                if (($normalized['driver'] ?? '')==='sqlite' && isset($profile['sqliteProgress'])) {
                    $path = $profile['sqliteProgress'];
                    $digest = $profile['progressSha256'] ?? '';
                    if (!is_string($path) || !str_starts_with($path,'/') || basename($path)!=='fmprogress.so'
                        || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D',$digest)) throw $error;
                    $normalized['nativeReads'] = true;
                    $normalized['sqliteProgress'] = [$path,$digest];
                }
                if (is_string($profile['reportsRoot'] ?? null) && str_starts_with($profile['reportsRoot'],'/')
                    && is_dir($profile['reportsRoot']) && realpath($profile['reportsRoot'])===realpath(\FileMagician\Core\Storage\State::workspace())
                    && \FileMagician\Core\Configuration\Projects::id()===null) $normalized['reports'] = true;
                if (is_int($profile['historyDays'] ?? null) && $profile['historyDays']>=1 && $profile['historyDays']<=365) {
                    $normalized['historyDays'] = $profile['historyDays'];
                }
                if (is_string($profile['backupRoot'] ?? null) && str_starts_with($profile['backupRoot'],'/')
                    && is_dir($profile['backupRoot']) && realpath($profile['backupRoot'])===realpath(\FileMagician\Core\Storage\State::workspace())
                    && \FileMagician\Core\Configuration\Projects::id()===null) $normalized['backups'] = true;
                if (is_array($profile['recovery'] ?? null)) $normalized['recovery'] = $profile['recovery'];
                if (($profile['dumpHistory'] ?? false)===true) $normalized['dumpHistory'] = true;
                if (is_string($profile['dumpPath'] ?? null)) $normalized['dumpPath'] = $profile['dumpPath'];
                if (($profile['replicationStatus'] ?? false)===true) $normalized['replicationStatus'] = true;
                if (($profile['maintenance'] ?? false)===true) $normalized['maintenance'] = true;
                if (($profile['allowAnalyze'] ?? false)===true) $normalized['allowAnalyze'] = true;
                if (isset($profile['querySeconds'])) {
                    if (!is_int($profile['querySeconds']) || $profile['querySeconds']<1 || $profile['querySeconds']>DatabaseAdapter::SQL_TIMEOUT) throw $error;
                    $normalized['querySeconds'] = $profile['querySeconds'];
                }
                $connections['env-' . $index] = $normalized;
            } catch (RuntimeException) {
                throw $error;
            }
        }
        return $connections;
    }

    public static function serverProfile(#[\SensitiveParameter] array $input, bool $environment, int $defaultPort): array
    {
        $name = $input['name'] ?? null;
        $schema = $input['schema'] ?? null;
        $user = $input['user'] ?? null;
        $password = $input['password'] ?? null;
        $host = $input['host'] ?? 'localhost';
        $rawPort = $input['port'] ?? $defaultPort;
        $port = filter_var($rawPort, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>65535]]);
        $ca = $environment ? ($input['sslCa'] ?? null) : null;
        if (!self::validIdentifier($name) || trim($name) === '' || strlen($name) > 120 || !self::validIdentifier($schema)
            || !self::validIdentifier($user) || trim($user) === '' || !is_string($password) || str_contains($password, "\0")
            || (!$environment && (strlen($password) > 1024 || preg_match('//u', $password) !== 1))
            || !is_string($host) || !preg_match('/^[a-z0-9][a-z0-9.-]{0,252}$/iD', $host)
            || (!is_string($rawPort) && !is_int($rawPort)) || $port === false
            || ($ca !== null && (!is_string($ca) || !str_starts_with($ca, '/')))) {
            throw new RuntimeException('Enter a valid connection name, database, host, port, username and password.', 400);
        }
        $name = trim($name);
        return compact('name', 'schema', 'user', 'password', 'host', 'port', 'ca');
    }

    public static function validIdentifier(mixed $value): bool
    {
        return is_string($value) && $value !== '' && strlen($value) <= 256 && preg_match('/^[^\x00-\x1f\x7f]+$/uD', $value) === 1;
    }

    public static function certificate(#[\SensitiveParameter] array $profile): ?string
    {
        if ($profile['ca'] !== null) return $profile['ca'];
        if (in_array(strtolower($profile['host']), ['localhost','127.0.0.1'], true)) return null;
        $locations = function_exists('openssl_get_cert_locations') ? openssl_get_cert_locations() : [];
        foreach (['ini_cafile','default_cert_file'] as $setting) {
            $candidate = $locations[$setting] ?? '';
            if ($candidate !== '' && is_file($candidate) && is_readable($candidate)) return $candidate;
        }
        throw new RuntimeException('The PHP host needs a trusted CA bundle to connect to a remote database.', 503);
    }
}
