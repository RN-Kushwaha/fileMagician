<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<section id="builderFormInbox" class="drawer" role="dialog" aria-labelledby="builderInboxTitle" hidden>
        <header>
            <h2 id="builderInboxTitle">Form inbox</h2>
            <button type="button" class="iconButton" data-close aria-label="Close form inbox">×</button>
        </header>
        <p class="inspectorHint">Open the deployed site on this host. Enter its folder relative to your workspace or leave blank for the workspace root.</p>
        <form>
            <input type="text" id="inboxFolder" aria-label="Deployed site folder" placeholder="Workspace root" maxlength="2048">
            <select id="inboxFilter" aria-label="Filter submissions"><option value="all">All</option><option value="unread">Unread</option></select>
            <button type="submit" class="primary">Open</button>
        </form>
        <div class="inboxPaging">
            <span id="inboxStatus" role="status"></span>
            <button id="inboxPrev" type="button" aria-label="Previous submissions" disabled>‹</button>
            <button id="inboxNext" type="button" aria-label="Next submissions" disabled>›</button>
        </div>
        <button type="button" id="inboxSignups" disabled>Download newsletter emails (CSV)</button>
        <div id="inboxStorage" class="inboxPaging" hidden>
            <span id="inboxBackend"></span>
            <button type="button" id="inboxEnableSqlite">Use SQLite</button>
            <a id="inboxBackup" download>Download backup</a>
            <label id="inboxRestoreLabel">Restore backup <input id="inboxRestore" type="file" accept=".ndjson"></label>
            <a id="inboxMail" target="_blank" rel="noopener">Open Mail</a>
        </div>
        <div id="inboxEntries"></div>
    </section>
