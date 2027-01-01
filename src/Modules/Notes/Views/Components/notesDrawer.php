<?php
declare(strict_types=1);
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderNotesDrawer(?string $notesProject): void
{
    ?>
<section id="notesPanel" class="drawer" role="dialog" aria-labelledby="notesTitle" data-project-name="<?= h($notesProject ?? '', ENT_QUOTES | ENT_SUBSTITUTE) ?>" hidden>
    <header class="notesHeader">
        <h2 id="notesTitle"><?= titlebarIcon('notebook') ?> Notes</h2>
        <?php if ($notesProject !== null): ?>
            <label class="notesPicker notesScopePicker">
                <?= titlebarIcon('folders') ?>
                <select id="notesScope" aria-label="Notebook">
                    <option value="project" selected><?= h($notesProject, ENT_QUOTES | ENT_SUBSTITUTE) ?> · Project</option>
                    <option value="account">Account notes</option>
                </select>
            </label>
        <?php endif ?>
        <div id="notesFilters" hidden>
            <label class="notesField">
                <input id="notesSearch" type="search" placeholder="Search notes…" aria-label="Search notes">
            </label>
            <label class="notesPicker">
                <select id="notesCategoryFilter" aria-label="Filter by category"></select>
            </label>
            <label class="notesPicker">
                <select id="notesTagFilter" aria-label="Filter by tag"></select>
            </label>
            <label class="notesPicker">
                <select id="notesSort" aria-label="Sort notes">
                    <option value="recent">Recently updated</option>
                    <option value="oldest">Oldest first</option>
                    <option value="az">Title A–Z</option>
                    <option value="za">Title Z–A</option>
                </select>
            </label>
        </div>
        <div class="notesFeedback toolbarControls">
            <p id="notesStatus" role="status"></p>
            <button type="button" id="notesRetry" class="iconButton" aria-label="Retry" title="Retry" hidden><?= titlebarIcon('refresh-cw') ?></button>
            <button type="button" id="notesReload" class="iconButton" aria-label="Load saved copy" title="Load saved copy" hidden><?= titlebarIcon('refresh-cw') ?></button>
        </div>
        <button type="button" id="notesNew" class="iconButton" title="New note" aria-label="New note" disabled><?= titlebarIcon('plus') ?></button>
        <button type="button" id="notesDone" class="iconButton" title="Done" aria-label="Done" hidden><?= titlebarIcon('check') ?></button>
        <button type="button" data-close aria-label="Close notes" title="Close notes" class="iconButton"><?= titlebarIcon('x') ?></button>
    </header>
    <div id="notesEmpty" role="status" hidden>
        <?= titlebarIcon('notebook') ?>
        <h3></h3>
        <p></p>
        <button type="button" id="notesClear" class="iconButton" aria-label="Clear filters" title="Clear filters" hidden><?= titlebarIcon('x') ?></button>
    </div>
    <div id="notesWorkspace" hidden>
        <div id="notesLibrary">
            <p id="notesCount" role="status"></p>
            <ul id="notesList" aria-label="Saved notes"></ul>
            <div id="notesPages" class="notesActions toolbarControls" hidden>
                <button id="notesPrevious" type="button" class="iconButton" title="Previous notes" aria-label="Previous notes"><?= titlebarIcon('chevron-right') ?></button>
                <button id="notesNext" type="button" class="iconButton" title="Next notes" aria-label="Next notes"><?= titlebarIcon('chevron-right') ?></button>
            </div>
        </div>
        <div id="notesDocument">
            <div id="notesReading">
                <div class="noteByline">
                    <button type="button" id="notesBack" class="iconButton" aria-label="All notes" title="All notes"><?= titlebarIcon('chevron-right') ?></button>
                    <h3 id="notesHeading" tabindex="-1"></h3>
                    <span id="notesUpdated"></span>
                    <div id="notesFiles" class="compactToolbar" role="group" aria-label="Note files"></div>
                    <button type="button" class="iconButton" id="notesEdit" aria-label="Edit note" title="Edit note"><?= titlebarIcon('edit') ?></button>
                    <button type="button" class="iconButton danger" id="notesDelete" aria-label="Delete note" title="Delete note"><?= titlebarIcon('trash') ?></button>
                </div>
                <div id="notesLabels"></div>
            </div>
            <div id="notesDetails" hidden>
                <div class="noteByline">
                    <input id="noteTitle" type="text" maxlength="140" aria-label="Note title" placeholder="Note title">
                </div>
                <input type="file" id="notesImportFile" accept=".json,application/json" hidden>
                <div class="notesFields">
                    <label class="notesField">
                        <input id="noteCategory" type="text" list="noteCategories" maxlength="64" aria-label="Category" placeholder="Add category" autocomplete="off">
                    </label>
                    <div class="notesField">
                        <div id="noteTagChips"></div>
                        <input id="noteTags" type="text" list="noteTagOptions" maxlength="256" aria-label="Tags" placeholder="Add tags…" title="Separate tags with commas or Enter" autocomplete="off">
                    </div>
                    <datalist id="noteCategories"></datalist>
                    <datalist id="noteTagOptions"></datalist>
                </div>
            </div>
            <div id="notesFormat" hidden class="notesToolbar" role="group" aria-label="Note formatting" inert></div>
            <input type="file" id="notesImageFile" accept="image/png,image/jpeg,image/webp,image/gif" hidden>
            <form id="notesLinkForm" class="notesActions toolbarControls" hidden>
                <input type="text" name="url" aria-label="Link or video URL" placeholder="https://example.com" required>
                <button type="submit" id="notesInsertUrl" class="iconButton" aria-label="Insert link" title="Insert link"><?= titlebarIcon('check') ?></button>
                <button type="button" id="notesCancelLink" class="iconButton" aria-label="Cancel" title="Cancel"><?= titlebarIcon('x') ?></button>
            </form>
            <div id="notesVideoPreview" hidden>
                <div class="notesActions toolbarControls">
                    <button type="button" id="notesCloseVideo" class="iconButton" aria-label="Close video" title="Close video"><?= titlebarIcon('x') ?></button>
                    <a id="notesOpenVideo" target="_blank" rel="noopener noreferrer">Open original video</a>
                </div>
                <iframe title="Video preview" sandbox="allow-scripts allow-same-origin allow-presentation"
                    referrerpolicy="strict-origin" allow="encrypted-media; fullscreen" allowfullscreen></iframe>
            </div>
            <div id="projectNotes" role="textbox" aria-multiline="true" aria-label="Note content" contenteditable="false"></div>
        </div>
    </div>
</section>
    <?php
}
