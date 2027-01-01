<?php if (!defined('FM_PUBLIC')) { http_response_code(404); exit; } ?>
<section id="mailThreads" hidden>
    <p id="mailThreadStatus" role="status"></p>
    <div id="mailInbox">
        <form id="mailThreadSearch" class="toolbar listTools" role="search">
            <input name="q" type="search" aria-label="Search conversations" maxlength="240" placeholder="Search sender, subject or message">
            <button class="iconButton" aria-label="Search" title="Search"><i data-lucide="search"></i></button>
            <select id="mailSource" aria-label="Inbox source">
                <option value="">Site forms</option>
            </select>
            <select name="mailFolder" aria-label="Folder">
                <option value="inbox">Inbox</option><option value="unread">Unread</option><option value="starred">Starred</option>
                <option value="drafts">Drafts</option><option value="archive">Archive</option><option value="spam">Spam</option><option value="trash">Trash</option>
            </select>
            <select id="mailboxFilter" aria-label="Filter email" hidden>
                <option value="all">All messages</option><option value="unread">Unread</option><option value="label">Labeled</option>
            </select>
        </form>
        <div class="compactToolbar">
            <small id="mailScope"></small>
        </div>
        <form method="post" id="mailMoveThreads" class="compactToolbar" hidden>
            <strong id="mailSelected"></strong>
            <button name="action" value="read">Mark read</button>
            <button name="action" value="unread">Mark unread</button>
            <button name="action" value="trash"><i data-lucide="trash-2"></i> Delete</button>
            <select name="destination" aria-label="Destination folder">
                <option value="archive">Archive</option><option value="inbox">Inbox</option><option value="spam">Spam</option>
            </select>
            <button name="action" value="move">Move</button>
        </form>
        <input id="mailSelectPage" type="checkbox" aria-label="Select all on page" disabled>
        <table id="mailTable"><tbody id="mailThreadList"></tbody></table>
        <div id="mailEmpty" class="listEmpty" hidden>
            <i data-lucide="inbox"></i>
            <h3></h3>
            <p></p>
            <button type="button" id="mailConnect" hidden><i data-lucide="mail"></i> Connected mailboxes</button>
            <button type="button" id="mailResetSearch">Clear search</button>
        </div>
        <div class="compactToolbar" hidden>
            <button type="button" id="mailThreadPrevious" disabled>Previous</button>
            <small id="mailPageNumber"></small>
            <button type="button" id="mailThreadNext" disabled>Next</button>
        </div>
    </div>
    <div id="mailReader" hidden>
        <section id="mailboxMessage" hidden>
            <h3 id="mailboxMessageSubject"></h3>
            <p id="mailboxMessageFrom"></p>
            <pre id="mailboxRaw"></pre>
        </section>
        <section id="mailThreadDetail" hidden>
            <h2 id="mailThreadTitle"></h2>
            <div id="mailThreadContext">
                <dl id="mailThreadAnswers"></dl>
                <p id="mailThreadSource"></p>
                <div id="mailMatched"><h3>Mailbox replies</h3><ul id="mailThreadIncoming"></ul></div>
            </div>
            <form method="post" id="mailThreadMetadata" class="mailFields mailGrid">
                <h3>Organization</h3>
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
            <form method="post" id="mailThreadReply">
                <h3 id="mailWriteTitle" hidden>Reply</h3>
                <label class="mailLine">From <select name="reference" aria-label="Sending connection"></select></label>
                <?php foreach (['to'=>'To','cc'=>'Cc','bcc'=>'Bcc'] as $field=>$label): ?>
                    <div class="mailLine" id="mail<?= $label ?>Row"<?= $field === 'to' ? '' : ' hidden' ?>>
                        <label for="mail<?= $label ?>"><?= $label ?></label>
                        <div class="toolbar mailChips">
                            <input id="mail<?= $label ?>" name="<?= $field ?>" type="text" inputmode="email" autocomplete="off"
                                autocapitalize="none" spellcheck="false" aria-label="<?= $field === 'to' ? 'Recipient' : $label ?>"
                                placeholder="<?= $field === 'to' ? 'Recipients' : 'Add recipients' ?>" title="Separate email addresses with commas">
                        </div>
                        <?php if ($field === 'to'): ?>
                            <div>
                                <button type="button" class="quiet compactButton" aria-controls="mailCcRow" aria-expanded="false">Cc</button>
                                <button type="button" class="quiet compactButton" aria-controls="mailBccRow" aria-expanded="false">Bcc</button>
                            </div>
                        <?php endif ?>
                    </div>
                <?php endforeach ?>
                <label class="mailLine">Subject <input name="subject" maxlength="240" placeholder="Add a subject" required></label>
                <div id="mailQuickReply" class="compactToolbar" hidden>
                    <select id="mailSavedReply" aria-label="Saved reply"></select>
                    <button type="button" id="mailInsertReply">Use template as text</button>
                </div>
                <div class="compactToolbar" id="mailFormat">
                    <select name="format" aria-label="Message format">
                        <option value="rich">Rich text</option>
                        <option value="text">Plain text</option>
                        <option value="html">HTML source</option>
                    </select>
                    <div id="mailFormatting" class="compactToolbar" role="group" aria-label="Text formatting"></div>
                </div>
                <div id="mailLink" class="toolbar" hidden>
                    <input type="url" placeholder="https://example.com" aria-label="Link URL">
                    <button type="button" class="compactButton">Apply link</button>
                    <button type="button" class="compactButton">Cancel</button>
                </div>
                <div id="mailEditor" contenteditable="true" role="textbox" aria-label="Message" aria-multiline="true" aria-required="true" spellcheck="true"></div>
                <textarea id="mailText" name="text" aria-label="Message" rows="10" maxlength="32000" hidden></textarea>
                <label id="mailSignature" hidden>Signature <textarea name="signature" rows="2" maxlength="2000"></textarea></label>
                <label id="mailSchedule" class="mailLine" hidden>Send later <input name="scheduled" type="datetime-local"></label>
                <input name="file" type="file" hidden>
                <div id="mailAttachment" class="toolbar" hidden>
                    <span></span>
                    <button type="button" class="iconButton" aria-label="Remove attachment" title="Remove attachment"><i data-lucide="x"></i></button>
                </div>
                <label hidden><input name="confirmLive" type="checkbox" value="1"> Confirm live delivery to all recipients</label>
                <div class="compactToolbar" id="mailSendBar">
                    <button class="primary"><i data-lucide="send"></i><span>Send message</span></button>
                    <button type="button" class="iconButton" aria-controls="mailSchedule" aria-expanded="false" aria-label="Schedule message" title="Schedule message"><i data-lucide="clock"></i></button>
                    <button type="button" class="iconButton" id="mailAttach" aria-label="Attach file" title="Attach file (up to 64 KiB)"><i data-lucide="paperclip"></i></button>
                    <button type="button" class="iconButton" aria-controls="mailSignature" aria-expanded="false" aria-label="Signature" title="Signature"><i data-lucide="pen-line"></i></button>
                    <button type="button" class="iconButton" id="mailSaveThreadDraft" aria-label="Save draft" title="Save draft"><i data-lucide="save"></i></button>
                    <button type="button" class="iconButton danger" id="mailClearThreadDraft" aria-label="Clear draft" title="Clear draft"><i data-lucide="trash-2"></i></button>
                </div>
            </form>
            <div id="mailThreadDelivery">
                <h3>Delivery history</h3>
                <ul id="mailThreadHistory"></ul>
            </div>
        </section>
    </div>
</section>
