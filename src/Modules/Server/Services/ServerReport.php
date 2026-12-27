<?php
declare(strict_types=1);

namespace FileMagician\Modules\Server\Services;

use FileMagician\Core\Storage\State;
use FileMagician\Modules\Server\Services\IniSettings;
use RuntimeException;
use Throwable;

final class ServerReport
{
    public static function data(string $query): array
    {
        // Keep request headers, environment variables and known secret-bearing settings out of the report.
        $matches = static fn($value) => $query === '' || stripos((string)$value, $query) !== false;
        $extensions = get_loaded_extensions();
        natcasesort($extensions);
        $settings = ini_get_all(null, true) ?: [];
        ksort($settings, SORT_NATURAL | SORT_FLAG_CASE);
        $filename = (string)ini_get('user_ini.filename');
        $warning = IniSettings::availability(PHP_SAPI, $filename, FM_PUBLIC);
        $file = FM_PUBLIC . '/' . $filename;
        $saved = [];
        $notice = '';
        try {
            if ($warning === null) $saved = IniSettings::read($file);
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                if ($warning !== null) throw new RuntimeException($warning);
                $name = $_POST['directive'] ?? null;
                $value = $_POST['value'] ?? null;
                $action = $_POST['action'] ?? null;
                if (!is_string($name) || !is_string($action) || !in_array($action, ['save','reset'], true)
                    || ($action === 'save' && !is_string($value))) throw new RuntimeException('Invalid request.');
                $lock = State::lock('php-settings.lock');
                IniSettings::update($file, $name, $action === 'reset' ? null : $value, $settings);
                fclose($lock);
                $saved = IniSettings::read($file);
                $notice = 'Saved. PHP may take up to ' . (int)ini_get('user_ini.cache_ttl') .
                    ' seconds to reload the file. Check the effective value after that time.';
            }
        } catch (Throwable $error) {
            httpResCode(400);
            $warning = $error->getMessage();
        }
        $buildInfo = \FileMagician\Modules\Server\Services\BuildInfo::current();
        $summary = [
            'Workspace'=>workspace()->path('/'),
            'Server name'=>$_SERVER['SERVER_NAME'] ?? 'Unavailable',
            'Server time'=>date('Y-m-d H:i:s T'),
            'Upload limit'=>ini_get('upload_max_filesize'),
            'POST size limit'=>ini_get('post_max_size'),
            'PHP version'=>PHP_VERSION,
            'Server interface'=>PHP_SAPI,
            'Web server'=>$_SERVER['SERVER_SOFTWARE'] ?? 'Unavailable',
            'Operating system'=>PHP_OS_FAMILY . ' · ' . php_uname('r'),
            'Architecture'=>php_uname('m'),
            'Timezone'=>date_default_timezone_get(),
            'PHP configuration file'=>php_ini_loaded_file() ?: 'None',
            'Additional configuration files'=>php_ini_scanned_files() ?: 'None',
            'Per-directory configuration file'=>ini_get('user_ini.filename') ?: 'Disabled',
            'Per-directory configuration cache (seconds)'=>ini_get('user_ini.cache_ttl'),
            'SQLite activity storage'=>extension_loaded('pdo_sqlite') ? 'Available' : 'Unavailable',
        ];

        $serverSearchUrl = routeUrl('server');
        $serverSettingsUrl = $query === '' ? $serverSearchUrl : routeUrl('server', ['q'=>$query]);
        $serverQueryRoute = !cleanRoutes();
        $serverProject = \FileMagician\Core\Configuration\Projects::slug();
        $summary = array_filter($summary, static fn($value, $name) => $matches($name . ' ' . $value), ARRAY_FILTER_USE_BOTH);
        $extensionCount = count($extensions);
        $extensionRows = [];
        foreach ($extensions as $extension) {
            $version = phpversion($extension);
            if ($matches($extension . ' ' . $version)) $extensionRows[$extension] = $version ?: 'Version unavailable';
        }
        $settingRows = [];
        foreach ($settings as $name=>$setting) {
            if (preg_match('/pass(word|wd)?|secret|token|api[_-]?key|credential/i', $name)) continue;
            $local = (string)($setting['local_value'] ?? '');
            $global = (string)($setting['global_value'] ?? '');
            if (!$matches($name . ' ' . $local . ' ' . $global)) continue;
            $access = (int)($setting['access'] ?? 0);
            $scopes = [];
            if ($access & INI_USER) $scopes[] = 'Runtime';
            if ($access & INI_PERDIR) $scopes[] = 'Directory';
            if ($access & INI_SYSTEM) $scopes[] = 'Server';
            $settingRows[$name] = [$local, $global, implode(', ', $scopes) ?: 'Unavailable', (bool)($access & (INI_USER | INI_PERDIR))];
        }

        return compact('buildInfo','summary','extensionCount','extensionRows','settingRows','filename','warning','notice','saved','serverSearchUrl','serverSettingsUrl','serverQueryRoute','serverProject');
    }
}
