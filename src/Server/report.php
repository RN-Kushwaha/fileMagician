<?php
declare(strict_types=1);

/** Render the authenticated host report and handle directory configuration updates. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
use FileMagician\Server\IniSettings;
use FileMagician\Storage\State;
// Keep request headers, environment variables and known secret-bearing settings out of the report.
$escape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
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
    http_response_code(400);
    $warning = $error->getMessage();
}
$buildInfo = FileMagician\Server\BuildInfo::current();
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
?>
<div id="serverReport">
    <section class="buildInformation" aria-labelledby="buildInformationTitle">
        <div class="buildInformationHeader">
            <h2 id="buildInformationTitle">Application build</h2>
            <button type="button" id="copyBuildInfo" data-version="<?= $escape($buildInfo['version']) ?>" data-build-id="<?= $escape($buildInfo['buildId']) ?>" data-verification="<?= $escape($buildInfo['status']) ?>"><i data-lucide="copy" aria-hidden="true"></i>Copy for bug report</button>
        </div>
        <dl>
            <div><dt>Version</dt><dd id="buildVersion"><?= $escape($buildInfo['version']) ?></dd></div>
            <div><dt>Build ID</dt><dd id="buildId"><?= $escape($buildInfo['buildId']) ?></dd></div>
            <div><dt>Verification</dt><dd id="buildVerification"><?= $escape($buildInfo['status']) ?></dd></div>
        </dl>
    </section>
    <form class="serverInfoSearch" method="get" action="<?= htmlspecialchars(routeUrl('server')) ?>">
        <?php if (!cleanRoutes()): ?><input type="hidden" name="route" value="server"><?php endif ?>
        <label for="serverSearch">Search the report</label>
        <input id="serverSearch" type="search" name="q" value="<?= $escape($query) ?>" placeholder="Extension, setting or value">
        <button class="primary">Search</button>
        <?php if ($query !== ''): ?><a href="<?= htmlspecialchars(routeUrl('server')) ?>">Clear</a><?php endif ?>
    </form>
    <section><h2>Server and PHP</h2><div class="serverInfoTable"><table><tbody>
        <?php foreach ($summary as $name=>$value): if (!$matches($name . ' ' . $value)) continue; ?>
        <tr><th scope="row"><?= $escape($name) ?></th><td><?php if ($name === 'Server time'): ?><time id="serverTime" data-server-time="<?= time() ?>" data-server-zone="<?= $escape(date_default_timezone_get()) ?>"><?= $escape($value) ?></time><?php else: ?><?= $escape($value) ?><?php endif ?></td></tr>
        <?php endforeach ?>
    </tbody></table></div></section>
    <section><h2>Loaded extensions <small><?= count($extensions) ?></small></h2>
        <div class="serverExtensions">
        <?php foreach ($extensions as $extension): $version = phpversion($extension); if (!$matches($extension . ' ' . $version)) continue; ?>
            <div><strong><?= $escape($extension) ?></strong><small><?= $escape($version ?: 'Version unavailable') ?></small></div>
        <?php endforeach ?>
        </div>
    </section>
    <section><h2>PHP configuration</h2>
        <p>Changes apply to this application directory and its subdirectories. They are written to <?= $escape($filename ?: 'the per-directory configuration file') ?> and may be overridden or rejected by your host. PHP extensions require host access. Avoid changes that could disable sign-in or expose errors.</p>
        <p>Values can contain letters, numbers, spaces and these characters: <code>_ . , : / + % = -</code>. For more complex values, edit the configuration through your hosting panel.</p>
        <?php if ($warning): ?><p class="serverInfoWarning" role="alert"><?= $escape($warning) ?></p><?php endif ?>
        <?php if ($notice): ?><p class="serverInfoNotice" role="status"><?= $escape($notice) ?></p><?php endif ?>
        <div class="serverInfoTable"><table><thead><tr><th>Directive</th><th>Effective value</th><th>Default value</th><th>Changeable at</th><th>Directory setting</th></tr></thead><tbody>
        <?php foreach ($settings as $name=>$setting):
            if (preg_match('/pass(word|wd)?|secret|token|api[_-]?key|credential/i', $name)) continue;
            $local = (string)($setting['local_value'] ?? '');
            $global = (string)($setting['global_value'] ?? '');
            if (!$matches($name . ' ' . $local . ' ' . $global)) continue;
            $access = (int)($setting['access'] ?? 0);
            $scopes = [];
            if ($access & INI_USER) $scopes[] = 'Runtime';
            if ($access & INI_PERDIR) $scopes[] = 'Directory';
            if ($access & INI_SYSTEM) $scopes[] = 'Server';
        ?>
        <tr><th scope="row"><?= $escape($name) ?></th><td><?= $local === '' ? '<em>Empty</em>' : $escape($local) ?></td><td><?= $global === '' ? '<em>Empty</em>' : $escape($global) ?></td><td><?= $escape(implode(', ', $scopes) ?: 'Unavailable') ?></td><td>
        <?php if ($access & (INI_USER | INI_PERDIR)): ?>
            <form method="post" action="<?= htmlspecialchars(routeUrl('server', $query !== '' ? ['q'=>$query] : [])) ?>" class="serverSetting">
                <input type="hidden" name="csrf" value="<?= $escape($_SESSION['csrf']) ?>">
                <input type="hidden" name="directive" value="<?= $escape($name) ?>">
                <input name="value" aria-label="<?= $escape('Value for ' . $name) ?>" value="<?= $escape($saved[$name] ?? $local) ?>" maxlength="512" <?= $warning ? 'disabled' : '' ?>>
                <button name="action" value="save" <?= $warning ? 'disabled' : '' ?>>Save</button>
                <?php if (array_key_exists($name, $saved)): ?><button name="action" value="reset" <?= $warning ? 'disabled' : '' ?>>Remove override</button><?php endif ?>
                <?php if (array_key_exists($name, $saved)): ?><small>Saved override: <?= $escape($saved[$name]) ?>. If the effective value remains different after the cache interval, the host may have rejected or overridden it.</small><?php endif ?>
            </form>
        <?php else: ?><small>Server configuration only</small><?php endif ?>
        </td></tr>
        <?php endforeach ?>
        </tbody></table></div>
    </section>
    <p class="serverInfoFootnote">This report omits environment variables, request headers and settings whose names indicate credentials. Treat the remaining server details as private.</p>
</div>
