<?php
declare(strict_types=1);
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderNotesDrawer(?string $notesProject): void
{
    ?>
<section id="notesPanel" class="drawer" role="dialog" aria-labelledby="notesTitle" data-project-name="<?= h($notesProject ?? '', ENT_QUOTES | ENT_SUBSTITUTE) ?>" hidden>
    <header class="notesHeader">
        <div>
            <h2 id="notesTitle">Notes</h2>
            <?php if ($notesProject !== null): ?>
                <select id="notesScope" aria-label="Notebook">
                    <option value="project" selected><?= h($notesProject, ENT_QUOTES | ENT_SUBSTITUTE) ?> · Project</option>
                    <option value="account">Account notes</option>
                </select>
            <?php else: ?>
                <p>Account notes</p>
            <?php endif ?>
        </div>
        <button type="button" data-close aria-label="Close notes" title="Close notes">×</button>
    </header>
    <div id="notesFormat" class="notesToolbar" role="group" aria-label="Note formatting" inert>
        <select id="notesBlock" aria-label="Text style">
            <option value="p">Paragraph</option>
            <option value="h2">Heading 1</option>
            <option value="h3">Heading 2</option>
            <option value="h4">Heading 3</option>
            <option value="blockquote">Quote</option>
            <option value="pre">Code block</option>
        </select>
        <div class="notesActions toolbarControls">
            <button type="button" data-command="bold" aria-label="Bold" aria-pressed="false" title="Bold"><b>B</b></button>
            <button type="button" data-command="italic" aria-label="Italic" aria-pressed="false" title="Italic"><i>I</i></button>
            <button type="button" data-command="underline" aria-label="Underline" aria-pressed="false" title="Underline"><u>U</u></button>
            <button type="button" data-command="strikeThrough" aria-label="Strikethrough" aria-pressed="false" title="Strikethrough"><s>S</s></button>
        </div>
        <div class="notesActions toolbarControls">
            <button type="button" data-command="insertUnorderedList" aria-pressed="false">Bullets</button>
            <button type="button" data-command="insertOrderedList" aria-pressed="false">Numbered list</button>
            <button type="button" id="notesAddLink" aria-controls="notesLinkForm" aria-expanded="false">Link</button>
        </div>
        <div class="notesActions toolbarControls">
            <button type="button" data-command="undo">Undo</button>
            <button type="button" data-command="redo">Redo</button>
        </div>
        <div class="notesActions toolbarControls">
            <button id="notesAddImage" type="button">Image</button>
            <button id="notesAddVideo" type="button" aria-controls="notesLinkForm" aria-expanded="false">Video</button>
            <button id="notesAddTable" type="button">Table</button>
            <button id="notesAddColumns" type="button">Columns</button>
            <input type="file" id="notesImageFile" accept="image/png,image/jpeg,image/webp,image/gif" hidden>
        </div>
    </div>
    <form id="notesLinkForm" class="notesActions toolbarControls" hidden>
        <input type="text" name="url" aria-label="Link or video URL" placeholder="https://example.com" required>
        <button type="submit" id="notesInsertUrl">Insert link</button>
        <button type="button" id="notesCancelLink">Cancel</button>
    </form>
    <div id="notesVideoPreview" hidden>
        <div class="notesActions toolbarControls">
            <button type="button" id="notesCloseVideo">Close video</button>
            <a id="notesOpenVideo" target="_blank" rel="noopener noreferrer">Open original video</a>
        </div>
        <iframe title="Video preview" sandbox="allow-scripts allow-same-origin allow-presentation"
            referrerpolicy="strict-origin" allow="encrypted-media; fullscreen" allowfullscreen></iframe>
    </div>
    <div id="projectNotes" role="textbox" aria-multiline="true" aria-label="Project notes" contenteditable="false"></div>
    <footer class="notesFooter">
        <div class="notesActions toolbarControls">
            <button type="button" class="primary" id="notesSave" disabled>Save now</button>
            <button type="button" id="notesImport" disabled>Import JSON</button>
            <button type="button" id="notesHtml" disabled>Download HTML</button>
            <button type="button" id="notesJson" disabled>Download JSON</button>
            <input type="file" id="notesImportFile" accept=".json,application/json" hidden>
        </div>
        <div class="notesActions toolbarControls">
            <p id="notesStatus" role="status"></p>
            <button type="button" id="notesRetry" hidden>Retry</button>
            <button type="button" id="notesReload" hidden>Load saved copy</button>
        </div>
    </footer>
</section>
    <?php
}
