<?php
declare(strict_types=1);

/** Render controls for the requested settings section. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<?php if ($section === 'appearance'): ?>
<div class="options">
    <label for="appearanceMode">Color mode</label>
    <select id="appearanceMode">
        <option value="light">Light</option>
        <option value="dark">Dark</option>
    </select>
    <span id="appearanceSkinLabel">Theme skin</span>
    <div id="appearanceSwatches" role="group" aria-labelledby="appearanceSkinLabel"></div>
    <label for="appearanceFolderView">File browser view</label>
    <select id="appearanceFolderView" data-folder-preference="folderView">
        <option value="list">List</option>
        <option value="grid">Grid</option>
        <option value="columns">Columns</option>
    </select>
    <label><input type="checkbox" data-folder-preference="folderHidden"> Show hidden files</label>
</div>
<?php elseif ($section === 'datetime'): ?>
<div class="options">
    <label for="dateFormat">Date format</label>
    <select id="dateFormat" data-pref="datetime.dateFormat">
        <option value="ymd">YYYY-MM-DD — 2024-11-22</option>
        <option value="ymd-slash">YYYY/MM/DD — 2024/11/22</option>
        <option value="dmy">DD/MM/YYYY — 22/11/2024</option>
        <option value="dmy-dash">DD-MM-YYYY — 22-11-2024</option>
        <option value="dmy-dot">DD.MM.YYYY — 22.11.2024</option>
        <option value="mdy">MM/DD/YYYY — 11/22/2024</option>
        <option value="mdy-dash">MM-DD-YYYY — 11-22-2024</option>
        <option value="dmy-short">DD MMM YYYY — 22 Nov 2024</option>
        <option value="mdy-short">MMM DD, YYYY — Nov 22, 2024</option>
        <option value="dmy-long">DD MMMM YYYY — 22 November 2024</option>
        <option value="mdy-long">MMMM DD, YYYY — November 22, 2024</option>
        <option value="locale">Browser locale</option>
    </select>
    <label for="timeFormat">Time format</label>
    <select id="timeFormat" data-pref="datetime.timeFormat">
        <option value="24">24-hour — 16:07:08</option>
        <option value="12">12-hour — 04:07:08 pm</option>
    </select>
    <p>Dates use your browser’s time zone. Server time is shown in the server’s configured time zone.</p>
    <p>Example: <output id="dateTimeExample"></output></p>
</div>
<?php elseif ($section === 'editor'): ?>
<div class="options">
        <label for="theme">Theme</label>
        <select id="theme">
            <option value="auto">Match application</option>
            <option value="eclipse">Eclipse</option>
            <option value="monokai">Monokai</option>
            <option value="textmate">TextMate</option>
        </select>
        <label for="font_size">Font size</label>
        <select id="font_size">
            <?php foreach ([10,11,12,13,14,15,16,17,18,20,22,25,30] as $size): ?>
                <option><?= $size ?>px</option>
            <?php endforeach ?>
        </select>
        <label for="soft_tab_size">Tab width</label>
        <input type="number" min="1" max="16" id="soft_tab_size">
        <?php foreach (['wrap_text'=>'Wrap text','soft_tab'=>'Use soft tabs','show_invisible'=>'Show invisible characters',
            'show_gutter'=>'Show line numbers','show_indent'=>'Show indent guides'] as $option => $label): ?>
            <label><input type="checkbox" id="<?= $option ?>"> <?= $label ?></label>
        <?php endforeach ?>
    </div>
<?php elseif ($section === 'image'): ?>
<div class="options">
            <label><input type="checkbox" data-pref="image.openTools" checked> Open image tools on desktop</label>
            <label for="imageZoom">Initial canvas zoom</label><select id="imageZoom" data-pref="image.zoom"><option value="fit">Fit image</option><option value="100">100%</option></select>
        </div>
<?php elseif ($section === 'markdown'): ?>
<div class="options">
            <label><input type="checkbox" data-pref="markdown.preview" checked> Show preview when opening Markdown</label>
        </div>
<?php elseif ($section === 'json'): ?>
<div class="options">
            <label><input type="checkbox" data-pref="json.preview" checked> Show formatted JSON when opening a file</label>
            <label for="jsonIndent">Indentation</label><select id="jsonIndent" data-pref="json.indent"><option value="2">2 spaces</option><option value="4">4 spaces</option></select>
        </div>
<?php elseif ($section === 'source'): ?>
<div class="options">
            <label><input type="checkbox" data-pref="source.history"> Open checkpoint history by default</label>
        </div>
<?php elseif ($section === 'shortcuts'): ?>
<p>Shortcuts can be intercepted by your browser or operating system.</p>
            <div class="options"><label><input type="checkbox" data-pref="shortcuts.search" checked> Enable Ctrl+Shift+F to search Explorer</label>
            <label><input type="checkbox" data-pref="shortcuts.history" checked> Enable Ctrl+Shift+H to open file history</label></div>
            <dl class="shortcutList"><dt>Ctrl/Cmd+S</dt><dd>Save current file</dd><dt>Ctrl/Cmd+F</dt><dd>Find in editor</dd>
            <dt>Ctrl/Cmd+,</dt><dd>Open settings in editor</dd><dt>Ctrl+B</dt><dd>Toggle Explorer</dd>
            <dt>Ctrl+&#96;</dt><dd>Toggle terminal</dd><dt>Ctrl/Cmd+Z</dt><dd>Undo in image editor</dd>
            <dt>Ctrl/Cmd+Shift+Z</dt><dd>Redo in image editor</dd><dt>Delete</dt><dd>Remove selected image layer</dd></dl>
<?php endif ?>
