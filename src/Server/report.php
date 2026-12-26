<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

$buildVersion = $escape($buildInfo['version']);
$buildId = $escape($buildInfo['buildId']);
$verification = $escape($buildInfo['status']);
$searchUrl = h($serverSearchUrl);
$searchQuery = $escape($query);
$clearSearch = $query !== '' ? '<a href="' . $searchUrl . '">Clear</a>' : '';
$hiddenFields = $serverQueryRoute ? '<input type="hidden" name="route" value="server">' : '';
if ($serverProject !== null) {
    $hiddenFields .= '<input type="hidden" name="project" value="' . $escape($serverProject) . '">';
}

$summaryHtml = '';
foreach ($summary as $name=>$value) {
    $nameText = $escape($name);
    $valueHtml = $escape($value);
    if ($name === 'Server time') {
        $timestamp = time();
        $timezone = $escape(date_default_timezone_get());
        $valueHtml = "<time id=\"serverTime\" data-server-time=\"$timestamp\" data-server-zone=\"$timezone\">$valueHtml</time>";
    }
    $summaryHtml .= "<tr><th scope=\"row\">$nameText</th><td>$valueHtml</td></tr>";
}

$extensionsHtml = '';
foreach ($extensionRows as $extension=>$version) {
    $extensionsHtml .= '<div><strong>' . $escape($extension) . '</strong><small>' . $escape($version) . '</small></div>';
}

$configName = $escape($filename ?: 'the per-directory configuration file');
$warningHtml = $warning ? '<p class="serverInfoWarning" role="alert">' . $escape($warning) . '</p>' : '';
$noticeHtml = $notice ? '<p class="serverInfoNotice" role="status">' . $escape($notice) . '</p>' : '';
$settingsUrl = h($serverSettingsUrl);
$csrf = $escape(csrfToken());
$disabled = $warning ? ' disabled' : '';
$settingsHtml = '';
foreach ($settingRows as $name=>[$local, $global, $scope, $editable]) {
    $directive = $escape($name);
    $localHtml = $local === '' ? '<em>Empty</em>' : $escape($local);
    $globalHtml = $global === '' ? '<em>Empty</em>' : $escape($global);
    $scopeText = $escape($scope);
    $control = '<small>Server configuration only</small>';
    if ($editable) {
        $label = $escape('Value for ' . $name);
        $inputValue = $escape($saved[$name] ?? $local);
        $override = '';
        if (array_key_exists($name, $saved)) {
            $savedValue = $escape($saved[$name]);
            $override = <<<HTML
                <button name="action" value="reset"{$disabled}>Remove override</button>
                <small>Saved override: {$savedValue}. If the effective value remains different after the cache interval, the host may have rejected or overridden it.</small>
                HTML;
        }
        $control = <<<HTML
            <form method="post" action="{$settingsUrl}" class="serverSetting">
                <input type="hidden" name="csrf" value="{$csrf}">
                <input type="hidden" name="directive" value="{$directive}">
                <input name="value" aria-label="{$label}" value="{$inputValue}" maxlength="512"{$disabled}>
                <button name="action" value="save"{$disabled}>Save</button>
                {$override}
            </form>
            HTML;
    }
    $settingsHtml .= "<tr><th scope=\"row\">$directive</th><td>$localHtml</td><td>$globalHtml</td><td>$scopeText</td><td>$control</td></tr>";
}

echo <<<HTML
<div id="serverReport">
    <section class="buildInformation" aria-labelledby="buildInformationTitle">
        <div class="buildInformationHeader">
            <h2 id="buildInformationTitle">Application build</h2>
            <button type="button" id="copyBuildInfo" data-version="{$buildVersion}" data-build-id="{$buildId}" data-verification="{$verification}"><i data-lucide="copy" aria-hidden="true"></i>Copy for bug report</button>
        </div>
        <dl>
            <div><dt>Version</dt><dd id="buildVersion">{$buildVersion}</dd></div>
            <div><dt>Build ID</dt><dd id="buildId">{$buildId}</dd></div>
            <div><dt>Verification</dt><dd id="buildVerification">{$verification}</dd></div>
        </dl>
    </section>
    <form class="serverInfoSearch" method="get" action="{$searchUrl}">
        {$hiddenFields}
        <label for="serverSearch">Search the report</label>
        <input id="serverSearch" type="search" name="q" value="{$searchQuery}" placeholder="Extension, setting or value">
        <button class="primary">Search</button>
        {$clearSearch}
    </form>
    <section><h2>Server and PHP</h2><div class="serverInfoTable"><table><tbody>
        {$summaryHtml}
    </tbody></table></div></section>
    <section><h2>Loaded extensions <small>{$extensionCount}</small></h2>
        <div class="serverExtensions">
            {$extensionsHtml}
        </div>
    </section>
    <section><h2>PHP configuration</h2>
        <p>Changes apply to this application directory and its subdirectories. They are written to {$configName} and may be overridden or rejected by your host. PHP extensions require host access. Avoid changes that could disable sign-in or expose errors.</p>
        <p>Values can contain letters, numbers, spaces and these characters: <code>_ . , : / + % = -</code>. For more complex values, edit the configuration through your hosting panel.</p>
        {$warningHtml}
        {$noticeHtml}
        <div class="serverInfoTable"><table><thead><tr><th>Directive</th><th>Effective value</th><th>Default value</th><th>Changeable at</th><th>Directory setting</th></tr></thead><tbody>
            {$settingsHtml}
        </tbody></table></div>
    </section>
    <p class="serverInfoFootnote">This report omits environment variables, request headers and settings whose names indicate credentials. Treat the remaining server details as private.</p>
</div>
HTML;
