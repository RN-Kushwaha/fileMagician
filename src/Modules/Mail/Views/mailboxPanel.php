<?php if (!defined('FM_PUBLIC')) { http_response_code(404); exit; } ?>
<details id="mailboxesPanel">
    <summary>Connected mailboxes</summary>
    <p>Review the latest 10 messages from the past 30 days. Refreshing reads headers only. Opening a message can mark it as read on the server.</p>
    <form method="post" id="mailboxConnection" class="mailFields">
        <label>Mailbox reference <input name="reference" pattern="[a-z][a-z0-9\-]{0,39}" required></label>
        <label>Display name <input name="name" maxlength="120" required></label>
        <label>Public IMAP hostname <input name="host" placeholder="imap.example.com" required></label>
        <label>TLS port <input name="port" type="number" min="1" max="65535" value="993" required></label>
        <label>Username <input name="username" maxlength="512" autocomplete="off"></label>
        <label>Password <input name="password" type="password" maxlength="2048" autocomplete="new-password"></label>
        <label>Sender or subject contains <input name="keyword" maxlength="100" placeholder="Optional keyword"></label>
        <label>Apply local label <input name="label" maxlength="40" placeholder="Optional label"></label>
        <label><input type="checkbox" name="scheduled" value="1"> Sync INBOX with live cron or worker</label>
        <div><button class="primary">Save mailbox</button></div>
    </form>
    <form method="post" id="mailboxRefresh" class="compactToolbar">
        <label>Mailbox <select name="mailbox" required></select></label>
        <label>IMAP folder <input name="mailFolder" list="imapFolders" value="INBOX" required></label>
        <datalist id="imapFolders"></datalist>
        <button type="button" id="mailboxListFolders">List folders</button>
        <button>Refresh mailbox</button>
        <button id="mailboxRemove" type="button" class="danger">Remove connection</button>
    </form>
    <form method="post" id="mailboxFolders" class="compactToolbar" hidden>
        <label>New folder name <input name="newFolder" required maxlength="101"></label>
        <button value="create">Create folder</button>
        <button value="rename">Rename selected folder</button>
    </form>
    <p id="mailboxStatus" role="status"></p>
    <label>Filter messages <select id="mailboxFilter">
        <option value="all">All recent messages</option><option value="unread">Unread on refresh</option>
        <option value="label">Labeled</option>
    </select></label>
    <ul id="mailboxMessages"></ul>
    <section id="mailboxMessage" hidden>
        <h3 id="mailboxMessageSubject"></h3>
        <p id="mailboxMessageFrom"></p>
        <pre id="mailboxRaw"></pre>
        <button type="button" id="mailboxDownload">Download EML</button>
    </section>
</details>
