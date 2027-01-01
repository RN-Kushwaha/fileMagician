<?php if (!defined('FM_PUBLIC')) { http_response_code(404); exit; } ?>
<section id="mailboxesPanel" hidden>
    <p id="mailboxStatus" role="status"></p>
    <div id="mailboxList" hidden></div>
    <div id="mailboxEditor" hidden>
        <form method="post" id="mailboxRefresh" class="compactToolbar">
            <input type="hidden" name="mailbox">
            <strong id="mailboxName"></strong>
            <label>IMAP folder <input name="mailFolder" list="imapFolders" value="INBOX" required></label>
            <datalist id="imapFolders"></datalist>
            <button type="button" id="mailboxListFolders">List folders</button>
            <button>Open inbox</button>
            <button id="mailboxRemove" type="button" class="danger">Remove connection</button>
        </form>
        <form method="post" id="mailboxFolders" class="compactToolbar" hidden>
            <label>New folder name <input name="newFolder" required maxlength="101"></label>
            <button value="create">Create folder</button>
            <button value="rename">Rename selected folder</button>
        </form>
        <form method="post" id="mailboxConnection" class="mailFields mailGrid">
            <h3><i data-lucide="mail"></i>Mailbox details</h3>
            <label>Mailbox reference <input name="reference" placeholder="support" pattern="[a-z][a-z0-9\-]{0,39}" required></label>
            <label>Display name <input name="name" placeholder="Customer support" maxlength="120" required></label>
            <label>Public IMAP hostname <input name="host" placeholder="imap.example.com" required></label>
            <label>TLS port <input name="port" type="number" min="1" max="65535" value="993" required></label>
            <label>Username <input name="username" maxlength="512" autocomplete="off"></label>
            <label>Password <input name="password" type="password" maxlength="2048" autocomplete="new-password"></label>
            <h3><i data-lucide="sliders-horizontal"></i>Filtering and sync</h3>
            <label>Sender or subject contains <input name="keyword" maxlength="100" placeholder="Optional keyword"></label>
            <label>Apply local label <input name="label" maxlength="40" placeholder="Optional label"></label>
            <label><input type="checkbox" name="scheduled" value="1"> Sync INBOX with live cron or worker</label>
        </form>
    </div>
</section>
