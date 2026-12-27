<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<!doctype html>
<html lang="en">
<head>
    <?php renderPageHead('Mail', csrfToken()); ?>
</head>
<body class="mailPage" data-page="mail" data-route-config="<?= h(json_encode(routeConfig(), JSON_THROW_ON_ERROR)) ?>"
    data-route-base="<?= h(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>">
    <?php renderPagebar('mail', 'Mail', routeUrl('mail', ['folder'=>$folder])); ?>
    <main class="mailWorkspace" aria-label="Mail workspace">
        <form id="mailSite" class="compactToolbar">
            <label>Deployed site folder <input name="folder" value="<?= h($folder) ?>" placeholder="Workspace root" maxlength="2048"></label>
            <button class="primary">Open site</button>
            <strong id="mailMode"><?= \FileMagician\Modules\Mail\Repositories\Connections::local() ? 'Capture environment' : 'Hosted environment' ?></strong>
        </form>
        <p>Choose the deployed site folder or configure the workspace root before deployment. Mail settings and messages are stored privately on this host.</p>
        <p id="mailStatus" role="status"></p>
        <div id="mailBody" hidden>
            <nav class="compactToolbar" aria-label="Mail tools"><a href="#emailDesigner">Email Template Designer</a><a href="#mailCatcher">Mail Catcher</a></nav>
            <?php require __DIR__ . '/designer.php'; ?>
            <?php require __DIR__ . '/audience.php'; ?>
            <?php require __DIR__ . '/campaignPanel.php'; ?>
            <?php require __DIR__ . '/conversationPanel.php'; ?>
            <?php require __DIR__ . '/mailboxPanel.php'; ?>
            <details open>
                <summary>Connections</summary>
                <label>Edit connection <select id="mailConnections"><option value="">New connection</option></select></label>
                <form method="post" id="mailConnection" class="mailFields">
                    <label>Reference <input name="reference" required maxlength="40" pattern="[a-z][a-z0-9\-]{0,39}" placeholder="support-mail"></label>
                    <label>Name <input name="name" required maxlength="120"></label>
                    <label>Delivery method <select name="mode"><option value="disabled">Disabled</option><option value="capture">Capture</option><option value="mail">PHP mail()</option><option value="smtp">SMTP</option><option value="brevo">Brevo API</option><option value="postmark">Postmark API</option></select></label>
                    <label>Sender name <input name="sender" maxlength="120"></label>
                    <label>From <input name="from" type="email" placeholder="sender@example.com" required></label>
                    <label>Reply-To <input name="replyTo" type="email"></label>
                    <fieldset id="mailSmtp" class="mailFields" hidden>
                        <legend>Authenticated SMTP</legend>
                        <label>Provider preset <select id="mailPreset">
                            <option value="">Custom</option><option>Brevo</option><option>Postmark</option>
                            <option>Amazon SES</option><option>SendGrid</option><option>Resend</option>
                        </select></label>
                        <label>Public SMTP hostname <input name="host"></label>
                        <label>Port <input name="port" type="number" min="1" max="65535" value="587"></label>
                        <label>TLS <select name="tls"><option value="starttls">STARTTLS</option><option value="smtps">Implicit TLS</option></select></label>
                        <label>Username <input name="username" autocomplete="off"></label>
                        <label>Password <input name="password" type="password" autocomplete="new-password"></label>
                    </fieldset>
                    <label id="mailProviderToken" hidden>Provider API token <input name="apiToken" type="password" autocomplete="new-password"></label>
                    <fieldset class="mailFields">
                        <legend>Sending and retries</legend>
                        <label>Timeout (seconds) <input name="timeout" type="number" min="2" max="30" value="8"></label>
                        <label>Daily limit <input name="daily" type="number" min="1" max="1000" value="50"></label>
                        <label>Retry interval (seconds) <input name="interval" type="number" min="10" max="86400" value="300"></label>
                        <label>Maximum attempts <input name="attempts" type="number" min="1" max="10" value="3"></label>
                        <label>Fallback after confirmed failure <select name="fallback"></select></label>
                    </fieldset>
                    <div class="compactToolbar"><button id="mailSaveConnection" class="primary">Save connection</button>
                        <button type="button" id="mailRemoveConnection" class="danger" hidden>Remove connection</button></div>
                </form>
                <p id="mailAvailability"></p>
            </details>
            <details>
                <summary>Site defaults and queue processing</summary>
                <form method="post" id="mailDefaults" class="mailFields">
                    <label id="mailInherit"><input name="inheritProject" type="checkbox" value="1"> Use connections and defaults from the project root</label>
                    <label>Local default <select name="local"></select></label>
                    <label>Hosted default <select name="hosted"></select></label>
                    <label>Intake test recipient <input name="captureTo" type="email" placeholder="Capture only"></label>
                    <label>Completed mail retention (days) <input name="retention" type="number" value="30" min="1" max="365"></label>
                    <label>Delete trashed submissions after days (0 keeps them) <input name="trashDays" type="number" min="0" max="3650" value="0"></label>
                    <label>Public site URL for subscriber links <input name="publicUrl" type="url" placeholder="https://example.com"></label>
                    <label>Brevo webhook password <input type="password" name="brevoSecret" minlength="32" maxlength="128" autocomplete="new-password"></label>
                    <label><input type="checkbox" name="clearBrevoSecret" value="1"> Disable Brevo webhooks</label>
                    <label>Postmark webhook password <input type="password" name="postmarkSecret" minlength="32" maxlength="128" autocomplete="new-password"></label>
                    <label><input type="checkbox" name="clearPostmarkSecret" value="1"> Disable Postmark webhooks</label>
                    <label>Private form webhook URL <input type="password" name="webhook" maxlength="1500" autocomplete="new-password"></label>
                    <label><input type="checkbox" name="clearWebhook" value="1"> Remove form webhook</label>
                    <label>Hosted form actions <select name="formActions">
                        <option value="disabled">Disabled</option><option value="capture">Capture</option><option value="live">Enable live automatic email</option>
                    </select></label>
                    <label>Queue processing <select name="execution">
                        <option value="manual">Manual</option><option value="request">On form requests</option>
                        <option value="cron">Cron</option><option value="worker">Background worker</option>
                    </select></label>
                    <div><button class="primary">Save defaults</button></div>
                </form>
                <p>Without a scheduler, processing depends on a site visit or manual run. Cron and worker modes run from the host’s PHP command line.</p>
            </details>
            <details open>
                <summary>Transport test</summary>
                <form method="post" id="mailTest" class="mailFields">
                    <label>Connection <select name="reference"></select></label>
                    <label>Test recipient <input name="to" type="email" required></label>
                    <label>Subject <input name="subject" value="fileMagician delivery test" required maxlength="256"></label>
                    <label>Simulation <select name="simulation"><option value="">None</option>
                        <option value="temporary">Temporary failure</option><option value="failed">Permanent failure</option></select></label>
                    <label>Plain text <textarea name="text" rows="3" maxlength="12000">This is a fileMagician transport test.</textarea></label>
                    <label>Test attachment (up to 64 KiB) <input name="attachmentFile" type="file"></label>
                    <label>HTML (optional) <textarea name="html" rows="3" maxlength="12000"></textarea></label>
                    <label><input type="checkbox" name="confirmLive" value="1"> Confirm delivery to this real address using the selected connection</label>
                    <div class="compactToolbar"><button type="button" id="mailDiagnose">Check connection</button><button class="primary">Send or capture test</button></div>
                </form>
                <p id="mailSender"></p>
            </details>
            <details open>
                <summary>Delivery queue and history</summary>
                <div class="compactToolbar"><button type="button" id="mailProcess">Process next due job</button><button type="button" id="mailRefresh">Refresh history</button><button type="button" id="mailClearHistory" class="danger">Clear finished history</button><span id="mailLastRun"></span></div>
                <label>Filter by submission reference <input id="mailFilter" type="search" value="<?= h(is_string($_GET['submission'] ?? null) ? $_GET['submission'] : '') ?>"></label>
                <ul id="mailJobs"></ul>
            </details>
            <details id="mailCatcher" open>
                <summary>Mail Catcher</summary>
                <p>Captured messages stay on this host. Preview blocks network requests.</p>
                <button type="button" id="mailClear" class="danger">Clear captured messages</button>
                <ul id="mailCaptured"></ul>
                <section id="mailPreview" aria-label="Captured message" hidden>
                    <h2 id="mailPreviewTitle"></h2>
                    <p id="mailPreviewRecipients"></p>
                    <div id="mailPreviewViews" class="compactToolbar">
                        <button type="button" data-view="desktop">Desktop HTML</button><button type="button" data-view="mobile">Mobile HTML</button>
                        <button type="button" data-view="text">Plain text</button><button type="button" data-view="headers">Headers</button>
                        <button type="button" data-view="raw">Raw MIME</button><button type="button" id="mailEml">Download EML</button>
                    </div>
                    <iframe id="mailPreviewHtml" sandbox title="Captured HTML preview" hidden></iframe>
                    <pre id="mailPreviewText"></pre>
                    <h3>Links, attachments and checks</h3>
                    <ul id="mailChecks"></ul>
                    <form method="post" id="mailReplay" class="mailFields" hidden>
                        <label>Live connection <select name="reference" required></select></label>
                        <label>Recipient <input name="to" type="email" required></label>
                        <label><input type="checkbox" name="confirmLive" value="1" required> I confirm live delivery to this address</label>
                        <div><button type="submit">Send a copy live</button></div>
                    </form>
                </section>
            </details>
        </div>
    </main>
    <?php renderStatusBar(\FileMagician\Core\Configuration\Projects::name() ?? 'Workspace', 'mail'); ?>
    <?php settingsDrawer(); ?>
    <?php renderToast(); ?>
    <script type="module" src="<?= h(assetUrl('assets/js/mail.js')) ?>"></script>
</body>
</html>
