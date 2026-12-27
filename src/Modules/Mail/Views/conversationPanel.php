<?php if (!defined('FM_PUBLIC')) { http_response_code(404); exit; } ?>
<details id="mailThreads">
    <summary>Conversations</summary>
    <form id="mailThreadSearch" class="compactToolbar">
        <label>Folder <select name="mailFolder">
            <option value="inbox">Inbox</option><option value="starred">Starred</option><option value="unread">Unread</option><option value="drafts">Drafts</option><option value="archive">Archive</option>
            <option value="spam">Spam</option><option value="trash">Trash</option>
        </select></label>
        <label>Search <input name="q" type="search"></label>
        <button>Search</button>
        <button type="button" id="mailCompose" hidden>Compose</button>
    </form>
    <p id="mailThreadStatus" role="status"></p>
    <ul id="mailThreadList"></ul>
    <form method="post" id="mailMoveThreads" class="compactToolbar" hidden>
        <label>Move selected to <select name="destination">
            <option value="archive">Archive</option><option value="inbox">Inbox</option>
            <option value="spam">Spam</option><option value="trash">Trash</option>
        </select></label>
        <button>Move selected</button>
    </form>
    <div class="compactToolbar">
        <button type="button" id="mailThreadPrevious" disabled>Previous</button>
        <button type="button" id="mailThreadNext" disabled>Next</button>
    </div>
    <section id="mailThreadDetail" hidden>
        <h2 id="mailThreadTitle"></h2>
        <div class="compactToolbar">
            <button type="button" id="mailThreadExport">Export conversation</button>
            <button type="button" id="mailThreadForward">Forward submission</button>
        </div>
        <dl id="mailThreadAnswers"></dl>
        <p id="mailThreadSource"></p>
        <h3>Mailbox replies</h3>
        <ul id="mailThreadIncoming"></ul>
        <h3>Delivery history</h3>
        <ul id="mailThreadHistory"></ul>
        <form method="post" id="mailThreadMetadata" class="mailFields">
            <label><input name="starred" type="checkbox" value="1"> Starred</label>
            <label>Move to <select name="folder">
                <option value="inbox">Inbox</option><option value="archive">Archive</option>
                <option value="spam">Spam</option><option value="trash">Trash</option>
            </select></label>
            <label>Priority <select name="priority"><option value="low">Low</option><option value="normal">Normal</option><option value="high">High</option></select></label>
            <label>Status <select name="status"><option value="open">Open</option><option value="waiting">Waiting</option><option value="resolved">Resolved</option></select></label>
            <label>Assigned to <input name="assignee" maxlength="120"></label>
            <label>Labels <input name="labels" maxlength="400"></label>
            <label>Internal notes <textarea name="notes" rows="5" maxlength="12000"></textarea></label>
            <div><button>Save organization</button></div>
        </form>
        <form method="post" id="mailThreadReply" class="mailFields">
            <label>Saved reply <select id="mailSavedReply"></select></label>
            <div><button type="button" id="mailInsertReply">Use template as text</button></div>
            <label>Connection <select name="reference"></select></label>
            <label>Recipient <input name="to" type="email" required></label>
            <label>Subject <input name="subject" maxlength="240" required></label>
            <label>Format <select name="format"><option value="text">Plain text</option><option value="html">HTML (allowlisted markup)</option></select></label>
            <label>Signature <textarea name="signature" rows="2" maxlength="2000"></textarea></label>
            <label>Attachment (up to 64 KiB) <input name="file" type="file"></label>
            <label>Message <textarea name="text" rows="6" maxlength="32000" required></textarea></label>
            <label>Send later (optional) <input name="scheduled" type="datetime-local"></label>
            <label><input name="confirmLive" type="checkbox" value="1"> Confirm delivery to this real address</label>
            <div class="compactToolbar">
                <button type="button" id="mailSaveThreadDraft">Save draft</button>
                <button type="button" id="mailClearThreadDraft">Clear draft</button>
                <button class="primary">Send or schedule message</button>
            </div>
        </form>
    </section>
</details>
