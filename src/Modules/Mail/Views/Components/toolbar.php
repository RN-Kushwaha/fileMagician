<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderMailHistory(): void
{
    ?>
    <div class="folderControls toolbarControls" id="mailNav" role="group" aria-label="Mail navigation">
        <button type="button" class="iconButton" id="mailBack" aria-label="Back" title="Back" disabled><i data-lucide="arrow-left"></i></button>
        <button type="button" class="iconButton" id="mailForward" aria-label="Forward" title="Forward" disabled><i data-lucide="arrow-right"></i></button>
    </div>
    <?php
}

function renderMailToolbar(): void
{
    ?>
    <div id="mailActions" inert>
        <div class="compactToolbar" data-mail-actions="conversations" hidden>
            <button id="mailCompose" aria-label="Compose" title="Compose" hidden><i data-lucide="square-pen"></i></button>
            <div class="compactToolbar" id="mailReaderActions" hidden>
                <button id="mailReply" aria-label="Reply" title="Reply"><i data-lucide="reply"></i></button>
                <button id="mailThreadForward" aria-label="Forward message" title="Forward message"><i data-lucide="forward"></i></button>
                <button id="mailOrganize" aria-label="Organize" title="Organize"><i data-lucide="tags"></i></button>
                <button id="mailThreadExport" aria-label="Export conversation" title="Export conversation"><i data-lucide="download"></i></button>
                <button id="mailboxDownload" aria-label="Download EML" title="Download EML"><i data-lucide="download"></i></button>
            </div>
        </div>
        <div class="compactToolbar" data-mail-actions="mailboxes" hidden>
            <button id="mailboxNew" aria-label="Connect mailbox" title="Connect mailbox" hidden><i data-lucide="plus"></i></button>
            <div class="compactToolbar" hidden>
                <button id="mailboxListBack" aria-label="Back to mailboxes" title="Back to mailboxes"><i data-lucide="x"></i></button>
                <button id="mailboxSave" form="mailboxConnection" aria-label="Save mailbox" title="Save mailbox" disabled><i data-lucide="save"></i></button>
            </div>
        </div>
        <div class="compactToolbar" data-mail-actions="subscribers" hidden>
            <button id="audienceAdd" aria-label="Import subscribers" title="Import subscribers" hidden><i data-lucide="upload"></i></button>
            <button id="audienceExport" aria-label="Export matching CSV" title="Export matching CSV"><i data-lucide="download"></i></button>
        </div>
        <div class="compactToolbar" data-mail-actions="campaigns" hidden>
            <button id="campaignNew" aria-label="New campaign" title="New campaign"><i data-lucide="plus"></i></button>
            <div class="compactToolbar" hidden>
                <button id="campaignRowsBack" aria-label="Back to campaigns" title="Back to campaigns"><i data-lucide="x"></i></button>
                <button id="campaignPreview" aria-label="Preview audience" title="Preview audience"><i data-lucide="users"></i></button>
            </div>
        </div>
        <div class="compactToolbar" data-mail-actions="connections" hidden>
            <button id="mailNew" aria-label="New connection" title="New connection" hidden><i data-lucide="plus"></i></button>
            <div class="compactToolbar" hidden>
                <button id="mailConnectionsBack" aria-label="Back to connections" title="Back to connections"><i data-lucide="x"></i></button>
                <button id="mailSaveConnection" form="mailConnection" aria-label="Save connection" title="Save connection"><i data-lucide="save"></i></button>
                <button id="mailRemoveConnection" class="danger" aria-label="Remove connection" title="Remove connection" hidden><i data-lucide="trash-2"></i></button>
            </div>
        </div>
        <div class="compactToolbar" data-mail-actions="settings" hidden>
            <button id="mailSaveDefaults" form="mailDefaults" aria-label="Save settings" title="Save settings"><i data-lucide="save"></i></button>
        </div>
        <div class="compactToolbar" data-mail-actions="test" hidden>
            <button id="mailDiagnose" aria-label="Check connection" title="Check connection"><i data-lucide="plug"></i></button>
            <button id="mailSendTest" form="mailTest" aria-label="Send test email" title="Send test email"><i data-lucide="send"></i></button>
        </div>
        <div class="compactToolbar" data-mail-actions="history" hidden>
            <button id="mailProcess" aria-label="Process next due job" title="Process next due job"><i data-lucide="play"></i></button>
            <button id="mailClearHistory" class="danger" aria-label="Clear finished history" title="Clear finished history"><i data-lucide="trash-2"></i></button>
        </div>
        <div class="compactToolbar" data-mail-actions="catcher" hidden>
            <button id="mailClear" class="danger" aria-label="Clear captured messages" title="Clear captured messages"><i data-lucide="trash-2"></i></button>
        </div>
    </div>
    <?php
}
