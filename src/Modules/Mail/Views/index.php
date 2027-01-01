<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<!doctype html>
<html lang="en">
<head>
    <?php renderPageHead($mailTitle . ' · Mail', csrfToken(), sidebar: true); ?>
</head>
<body class="systemPage mailPage" data-page="mail" data-route-config="<?= h(json_encode(routeConfig(), JSON_THROW_ON_ERROR)) ?>"
    data-route-base="<?= h(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>" data-login-url="<?= h(authUrl()) ?>">
    <?php renderPagebar('mail', $mailTitle, $refreshUrl); ?>
    <div class="systemLayout">
    <aside class="workspaceSidebar systemNav" id="systemSidebar" aria-label="Mail sections">
        <button id="mailCreate" type="button" class="primary" hidden><i data-lucide="square-pen"></i> Compose</button>
        <nav id="mailMenu" class="sectionNav mailNav" aria-label="Mail tools">
            <?php $icons = ['conversations'=>'inbox','mailboxes'=>'mail','templates'=>'layers','subscribers'=>'users',
                'campaigns'=>'send','connections'=>'plug','test'=>'flask-conical','history'=>'rotate-ccw',
                'catcher'=>'download','settings'=>'sliders-horizontal']; ?>
            <?php
            $groups = [];
            foreach ($views as $key => $item) {
                if (isset($item[2])) $group = $key;
                $groups[$group][$key] = $item;
            }
            foreach ($groups as $group => $items): ?>
                <button type="button" id="mailGroup-<?= h($group) ?>" aria-expanded="true" aria-controls="mailLinks-<?= h($group) ?>"><?= titlebarIcon('chevron-right') ?><?= h($views[$group][2]) ?></button>
                <div id="mailLinks-<?= h($group) ?>" role="group" aria-labelledby="mailGroup-<?= h($group) ?>">
                    <?php foreach ($items as $key => $item):
                        $params = ['view'=>$key] + $siteParams + ($key === 'history' ? $historyParams : []);
                        ?>
                        <a data-mail-view="<?= h($key) ?>" aria-controls="<?= h($item[0]) ?>" href="<?= h(routeUrl('mail', $params)) ?>"
                            <?= $view === $key ? 'aria-current="page"' : '' ?>><i data-lucide="<?= h($icons[$key]) ?>"></i><?= h($item[1]) ?></a>
                        <?php if ($key === 'conversations'): ?>
                            <section id="mailFolders" aria-label="Site form folders"></section>
                        <?php endif ?>
                    <?php endforeach ?>
                </div>
            <?php endforeach ?>
        </nav>
    </aside>
    <?php renderSidebarGrip(); ?>
    <main class="mailWorkspace" aria-label="Mail workspace">
        <p id="mailStatus" role="status"></p>
        <form id="mailSite" hidden>
            <h3><i data-lucide="layers"></i><label for="mailFolder">Deployed site folder</label></h3>
            <div class="compactToolbar">
                <input id="mailFolder" name="folder" value="<?= h($folder) ?>" placeholder="Workspace root" maxlength="2048" aria-describedby="mailFolderHelp">
                <button>Open site</button>
            </div>
            <p id="mailFolderHelp">Use a workspace-relative path or leave blank for the root. Each site has separate settings and messages.</p>
        </form>
        <div id="mailBody" hidden>
            <?php
            require __DIR__ . '/conversationPanel.php';
            require __DIR__ . '/mailboxPanel.php';
            require __DIR__ . '/designer.php';
            require __DIR__ . '/audience.php';
            require __DIR__ . '/campaignPanel.php';
            ?>
            <section id="mailConnectionPanel" hidden>
                <div id="mailConnections"></div>
                <div id="connectionEditor" hidden>
                    <form method="post" id="mailConnection" class="mailSplit">
                        <section class="mailFields mailGrid">
                            <h3><i data-lucide="plug"></i><span>Connection details</span></h3>
                            <label>Reference <input name="reference" required maxlength="40" pattern="[a-z][a-z0-9\-]{0,39}" placeholder="support-mail"><small>Lowercase letters, digits and hyphens.</small></label>
                            <label>Display name <input name="name" required maxlength="120" placeholder="Customer support"></label>
                            <label class="mailWide">Delivery method <select name="mode"><option value="disabled">Disabled</option><option value="capture">Capture</option><option value="mail">PHP mail()</option><option value="smtp">SMTP</option><option value="brevo">Brevo API</option><option value="postmark">Postmark API</option></select></label>
                            <fieldset id="mailSmtp" class="mailFields mailGrid" hidden>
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
                        </section>
                        <section class="mailFields mailGrid">
                            <h3><i data-lucide="mail"></i>Sender identity</h3>
                            <label>Sender name <input name="sender" maxlength="120"></label>
                            <label>From address <input name="from" type="email" placeholder="sender@example.com" required></label>
                            <label class="mailWide">Reply-To (optional) <input name="replyTo" type="email"></label>
                            <details>
                                <summary>Sending limits and retries</summary>
                                <div class="mailFields mailGrid">
                                    <label>Timeout (seconds) <input name="timeout" type="number" min="2" max="30" value="8"></label>
                                    <label>Daily limit <input name="daily" type="number" min="1" max="1000" value="50"></label>
                                    <label>Retry interval (seconds) <input name="interval" type="number" min="10" max="86400" value="300"></label>
                                    <label>Maximum attempts <input name="attempts" type="number" min="1" max="10" value="3"></label>
                                    <label>Fallback after confirmed failure <select name="fallback"></select></label>
                                </div>
                            </details>
                        </section>
                    </form>
                    <p id="mailAvailability"></p>
                </div>
            </section>
            <section id="mailDefaultsPanel" hidden>
                <form method="post" id="mailDefaults" class="mailSplit">
                    <section class="mailFields mailGrid">
                        <h3><i data-lucide="send"></i>Sending and queue processing</h3>
                        <label id="mailInherit"><input name="inheritProject" type="checkbox" value="1"> Use connections and defaults from the project root</label>
                        <label>Local default <select name="local"></select></label>
                        <label>Hosted default <select name="hosted"></select></label>
                        <label>Intake test recipient <input name="captureTo" type="email" placeholder="Capture only"></label>
                        <label>Hosted form actions <select name="formActions">
                            <option value="disabled">Disabled</option><option value="capture">Capture</option><option value="live">Enable live automatic email</option>
                        </select></label>
                        <label class="mailWide">Queue processing <select name="execution">
                            <option value="manual">Manual</option><option value="request">On form requests</option>
                            <option value="cron">Cron</option><option value="worker">Background worker</option>
                        </select></label>
                        <small class="mailWide">Cron and worker modes require a scheduled command on the host.</small>
                    </section>
                    <section class="mailFields mailGrid">
                        <h3><i data-lucide="rotate-ccw"></i>Retention and subscription links</h3>
                        <label>Completed mail retention (days) <input name="retention" type="number" value="30" min="1" max="365"></label>
                        <label>Trash retention (days) <input name="trashDays" type="number" min="0" max="3650" value="0"><small>Set to 0 to keep all.</small></label>
                        <label class="mailWide">Public site URL for subscriber links <input name="publicUrl" type="url" placeholder="https://example.com"></label>
                        <details>
                            <summary>Webhook credentials</summary>
                            <div class="mailFields">
                            <small class="mailWide">Leave saved credentials blank to keep them unchanged.</small>
                            <label>Brevo webhook password <input type="password" name="brevoSecret" minlength="32" maxlength="128" autocomplete="new-password"></label>
                            <label><input type="checkbox" name="clearBrevoSecret" value="1"> Disable Brevo webhooks</label>
                            <label>Postmark webhook password <input type="password" name="postmarkSecret" minlength="32" maxlength="128" autocomplete="new-password"></label>
                            <label><input type="checkbox" name="clearPostmarkSecret" value="1"> Disable Postmark webhooks</label>
                            <label>Private form webhook URL <input type="password" name="webhook" maxlength="1500" autocomplete="new-password"></label>
                            <label><input type="checkbox" name="clearWebhook" value="1"> Remove form webhook</label>
                            </div>
                        </details>
                    </section>
                </form>
            </section>
            <section id="mailTestPanel" hidden>
                <form method="post" id="mailTest" class="mailSplit">
                    <section class="mailFields">
                        <h3><i data-lucide="plug"></i>Delivery</h3>
                        <label>Connection <select name="reference"></select></label>
                        <label>Test recipient <input name="to" type="email" placeholder="you@example.com" required></label>
                        <label>Simulation <select name="simulation"><option value="">None</option>
                            <option value="temporary">Temporary failure</option><option value="failed">Permanent failure</option></select></label>
                        <p id="mailSender"></p>
                        <label hidden><input type="checkbox" name="confirmLive" value="1"> I confirm delivery to this real address using the selected connection</label>
                    </section>
                    <section class="mailFields">
                        <h3><i data-lucide="mail"></i>Test message</h3>
                        <label class="mailWide">Subject <input name="subject" value="fileMagician delivery test" required maxlength="256"></label>
                        <label>Plain text <textarea name="text" rows="6" maxlength="12000">This is a fileMagician transport test.</textarea></label>
                        <details>
                            <summary>HTML alternative</summary>
                            <textarea name="html" aria-label="HTML (optional)" rows="5" maxlength="12000" placeholder="Add an HTML version of this message"></textarea>
                        </details>
                        <label class="mailWide">Attachment (optional, up to 64 KiB) <input name="attachmentFile" type="file"></label>
                    </section>
                </form>
            </section>
            <section id="mailHistory" hidden>
                <section id="mailSummary" aria-label="Delivery status" hidden>
                    <dl>
                        <div><dt>Default sender</dt><dd id="mailDefaultSender"></dd></div>
                        <div><dt>Saved connections</dt><dd id="mailConnectionCount"></dd></div>
                        <div><dt>Waiting for delivery</dt><dd id="mailPendingCount"></dd></div>
                        <div><dt>Captured messages</dt><dd id="mailCaptureCount"></dd></div>
                    </dl>
                    <div class="toolbar"><small id="mailEnvironmentHint"></small><small id="mailLastRun"></small></div>
                </section>
                <div id="mailJobs" data-submission="<?= h($submission) ?>"></div>
                <dialog class="drawer" id="jobDetails" aria-labelledby="jobTitle"></dialog>
            </section>
            <section id="mailCatcher" hidden>
                <p>Captured messages stay on this host. Preview blocks network requests.</p>
                <div id="mailCaptured"></div>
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
                    <form method="post" id="mailReplay" class="mailFields mailGrid" hidden>
                        <label>Live connection <select name="reference" required></select></label>
                        <label>Recipient <input name="to" type="email" required></label>
                        <label><input type="checkbox" name="confirmLive" value="1" required> I confirm live delivery to this address</label>
                        <div><button type="submit">Send a copy live</button></div>
                    </form>
                </section>
            </section>
        </div>
    </main>
    </div>
    <?php
    renderStatusBar((\FileMagician\Core\Configuration\Projects::name() ?? 'Workspace') . ' · ' . ($folder ?: 'Workspace root'), 'mail');
    settingsDrawer();
    renderToast();
    ?>
    <section id="emailLinkPanel" class="inlinePanel compactFormPanel" hidden role="dialog" aria-labelledby="emailLinkTitle">
        <header>
            <h2 id="emailLinkTitle">Insert link</h2>
            <button type="button" class="iconButton" data-close aria-label="Close" title="Close"><i data-lucide="x"></i></button>
        </header>
        <form novalidate>
            <label class="compactField">
                <span>Link address <span id="emailLinkError" role="alert" hidden></span></span>
                <input type="url" required placeholder="https://example.com" aria-describedby="emailLinkError" autocomplete="off">
            </label>
            <div class="toolbar">
                <button type="reset">Cancel</button>
                <button type="submit" class="primary">Apply link</button>
            </div>
        </form>
    </section>
    <script type="module" src="<?= h(assetUrl('assets/js/mail.js')) ?>"></script>
</body>
</html>
