<?php
declare(strict_types=1);

/** File navigation, selection and preview controls for the shared titlebar. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderFileToolbar(): void
{
    ?>
    <div class="folderControls toolbarControls" id="folderNav" role="group" aria-label="Workspace navigation"></div>
    <div id="folderToolbar" class="toolbarControls" aria-label="Folder toolbar" role="group" hidden>
        <h1 id="folderName"></h1>
        <div class="folderControls toolbarControls" id="folderTools" role="group" aria-label="Create and upload">
            <div class="folderControls toolbarControls" id="folderCreateTools" role="group" aria-label="Create items"></div>
        </div>
        <div class="folderControls toolbarControls" id="folderSelection" role="group" aria-label="Selection">
            <button type="button" id="selectAll" title="Select all" aria-label="Select all" aria-pressed="false" disabled></button>
        </div>
        <div class="folderControls toolbarControls" id="folderViews" role="group" aria-label="Folder views"></div>
        <button id="folderMoreButton" popovertarget="folderMore" title="More folder actions" aria-label="More folder actions"></button>
        <div id="folderMore" class="menu" popover aria-label="Folder actions">
            <div id="folderItemActions" role="group" aria-label="Item actions"></div>
        </div>
        <div id="folderViewMenu" class="menu" popover role="group" aria-label="Folder view"></div>
        <div id="folderSortFilter" class="menu" popover aria-label="Sort and filter files">
            <div class="sortFilterHeading">
                <strong>Sort &amp; filter</strong>
                <div class="sortFilterHelp">
                    <button type="button" id="folderSortHelp" aria-label="About sorting and filtering" aria-describedby="folderSortHelpText" aria-expanded="false"><i data-lucide="info"></i></button>
                    <div id="folderSortHelpText" class="sortFilterTooltip" role="tooltip">Folders stay above files; their sizes are not calculated. Controls affect the current folder.</div>
                </div>
            </div>
            <div class="sortFilterRows menuFields">
            <label for="folderSortKey">Sort by</label>
            <select id="folderSortKey" aria-label="Sort by">
                <option value="name">Name</option><option value="size">Size</option>
                <option value="modified">Last modified</option><option value="type">Type</option>
            </select>
            <label for="folderSortOrder">Order</label>
            <select id="folderSortOrder" aria-label="Sort order">
                <option value="asc">Ascending</option><option value="desc">Descending</option>
            </select>
            <label for="folderTypeFilter">Show</label>
            <select id="folderTypeFilter" aria-label="Filter file type"></select>
            </div>
            <label class="hiddenFilesOption"><input type="checkbox" id="folderHidden"> Show hidden files</label>
        </div>
    </div>
    <div id="previewToolbar" class="toolbarControls" role="group" aria-label="File preview toolbar" hidden>
        <div class="previewInfo"><strong id="previewName"></strong><small id="previewDetails"></small></div>
        <button id="imageZoom" class="previewAction" data-image-action type="button" title="Show image at actual size" aria-label="Show image at actual size">Fit</button>
        <a id="downloadImage" class="previewAction" data-image-action aria-label="Download image" title="Download image"><i data-lucide="download"></i></a>
        <a id="editImage" class="previewAction" data-image-action target="_blank" rel="noopener noreferrer" aria-label="Edit image" title="Edit image"><i data-lucide="pencil"></i></a>
        <button id="previewMenuButton" class="previewAction" type="button" popovertarget="previewMenu" aria-label="Preview actions" title="Preview actions"><i data-lucide="ellipsis"></i></button>
        <div id="previewMenu" class="menu" popover aria-label="Preview actions">
            <button type="button" data-preview-copy="link"><i data-lucide="link-2"></i>Copy link</button>
            <div data-copy-path></div>
        </div>
    </div>
    <?php
}
