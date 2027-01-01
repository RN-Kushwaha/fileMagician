<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
if (!$hasWorkspace): ?>
    <p>Open a project to manage storage.</p>
<?php else:
    $sqlite = \FileMagician\Core\Storage\StorageManager::backend() === 'sqlite';
    $systemAvailable = \FileMagician\Core\Storage\Database::open() !== null;
    $managed = getenv('FM_TIMEZONE') !== false || isset(\FileMagician\Core\Configuration\Config::load()['FM_TIMEZONE']);
?>
<div id="databaseStorage">
    <p>Sign-in · <?= usesEnvAccount() ? 'Server configuration' : ($sqlite ? 'users.sqlite' : 'Private files') ?><br>
        Application settings · <?= $sqlite ? 'system.sqlite' : 'Private files' ?></p>
    <?php if ($managed || \FileMagician\Core\Configuration\Projects::mode() === 'readonly'): ?>
        <p>Application time zone · <?= h(date_default_timezone_get()) ?><?= $managed ? ' (server configuration)' : '' ?></p>
    <?php else: ?>
        <form id="storageTimezone" class="retentionSettings">
            <label>Application time zone
                <input name="timezone" list="storageZones" value="<?= h(date_default_timezone_get()) ?>" required maxlength="64">
            </label>
            <datalist id="storageZones">
                <?php foreach (timezone_identifiers_list() as $zone): ?><option value="<?= h($zone) ?>"></option><?php endforeach ?>
            </datalist>
            <button>Save time zone</button>
        </form>
        <p role="status" id="timezoneMessage"></p>
    <?php endif ?>
    <?php if (!$systemAvailable): ?><p>Manager databases are unavailable. File editing remains available.</p><?php endif ?>
    <form id="storageSource" class="retentionSettings">
        <label>Database
            <select name="database">
                <option value="system"<?= $systemAvailable ? '' : ' disabled' ?>>System</option>
                <option value="users"<?= $systemAvailable ? '' : ' disabled' ?>>User &amp; workspaces</option>
                <option value="mail">Mail &amp; forms</option>
            </select>
        </label>
        <label hidden>Site folder
            <input name="folder" placeholder="Workspace root" maxlength="2048">
        </label>
        <button>Refresh</button>
    </form>
    <p role="status" id="storageMessage"></p>
    <div id="storageReport" class="storageOverview" hidden>
        <section class="storageCard">
            <h3 id="databaseName"></h3>
            <p class="storageTotal"><strong id="databaseSize"></strong><span id="databaseSpace"></span></p>
            <table aria-label="Database usage by module">
                <thead><tr><th scope="col">Module</th><th scope="col">Records</th><th scope="col">Space</th></tr></thead>
                <tbody></tbody>
            </table>
        </section>
        <form id="storageRetention" class="storageCard">
            <h3>Retention in days</h3>
            <div class="retentionFields storageMetrics"></div>
            <p id="storagePolicy"></p>
            <button class="primary">Save retention</button>
        </form>
        <section class="storageCard">
            <h3>Maintenance</h3>
            <p id="storageLast"></p>
            <div class="toolbar">
                <button data-operation="check">Check integrity</button>
                <button data-operation="backup">Create backup</button>
                <button data-operation="compact">Compact</button>
                <button data-operation="cleanup" class="danger">Clean up</button>
            </div>
            <p>Backups stay in the private database folder on the server. Move snapshots off the host and remove old copies to free space.</p>
        </section>
    </div>
</div>
<?php endif ?>
