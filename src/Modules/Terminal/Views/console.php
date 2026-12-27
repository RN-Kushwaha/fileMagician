<?php
declare(strict_types=1);

/**
 * Workspace prompt and optional provider panel. The embedded
 * terminal only loads after a click and handles its own login and commands.
 */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<section id="console" hidden aria-label="Terminal">
    <div id="terminalGrip" class="resizeGrip" role="separator" aria-label="Terminal height" aria-orientation="horizontal" tabindex="0"></div>
    <header>
        <?php if ($provider || $localTerminalPort): ?>
        <div class="terminalModes toolbarControls" role="group" aria-label="Terminal mode">
            <button id="terminalWorkspaceMode" aria-pressed="true" title="Workspace file commands">Workspace</button>
            <button id="systemMode" aria-pressed="false" title="Open the system terminal"
                    data-port="<?= $localTerminalPort ?? '' ?>">System</button>
        </div>
        <?php endif ?>
        <div id="terminalTabs" role="tablist" aria-label="Terminal tabs"></div>
        <div class="terminalActions toolbarControls" role="group" aria-label="Terminal controls">
            <button id="newConsole" title="New tab (Alt+T)" aria-label="New terminal tab"><i data-lucide="plus"></i></button>
            <div id="terminalTools" class="toolbarControls">
                <div class="terminalToolGroup toolbarControls" role="group" aria-label="Split panes">
                    <button id="splitRight" title="Split right (Alt+D)" aria-label="Split vertically"><i data-lucide="columns-2"></i></button>
                    <button id="splitDown" title="Split down (Alt+Shift+D)" aria-label="Split horizontally"><i data-lucide="rows-2"></i></button>
                    <button id="closePane" title="Close pane (Alt+W)" aria-label="Close pane"><i data-lucide="trash-2"></i></button>
                </div>
                <div class="terminalToolGroup toolbarControls" role="group" aria-label="Terminal font size">
                    <button id="terminalFontDown" title="Decrease terminal font size" aria-label="Decrease terminal font size"></button>
                    <button id="terminalFontUp" title="Increase terminal font size" aria-label="Increase terminal font size"></button>
                </div>
                <?php if ($provider && !$localTerminalPort): ?>
                <a id="providerLink" hidden target="_blank" rel="noopener noreferrer" title="Open System terminal separately"
                   aria-label="Open System terminal separately" href="<?= h($provider['url']) ?>"><i data-lucide="external-link"></i></a>
                <?php endif ?>
                <button id="minimizeConsole" title="Hide terminal" aria-label="Hide terminal"><i data-lucide="minus"></i></button>
            </div>
            <button id="terminalMore" popovertarget="terminalOverflow" title="More terminal controls" aria-label="More terminal controls" hidden><i data-lucide="ellipsis"></i></button>
            <button id="terminalHelp" popovertarget="terminalShortcuts" title="Shortcuts" aria-label="Terminal shortcuts"><i data-lucide="keyboard"></i></button>
            <button id="expandConsole" title="Fullscreen (Alt+Enter)" aria-label="Fullscreen"><i data-lucide="maximize"></i></button>
            <button id="closeConsole" title="Close all terminals" aria-label="Close terminal"><i data-lucide="x"></i></button>
        </div>
    </header>
    <div id="transcript"></div>
    <span class="visuallyHidden" id="consoleHint" role="status"></span>
    <div id="terminalOverflow" class="menu" popover aria-label="More terminal controls"></div>
    <div id="terminalShortcuts" class="menu" popover>
        <strong>Terminal shortcuts</strong>
        <dl>
            <dt>New / rename / close pane</dt><dd>Alt T · F2 · Alt W</dd>
            <dt>Split right / down</dt><dd>Alt D · Alt Shift D</dd>
            <dt>Switch tab / pane</dt><dd>Alt 1–9 · Alt Arrow</dd>
            <dt>Fullscreen / hide</dt><dd>Alt Enter · Ctrl &#96;</dd>
            <dt>Font size / reset</dt><dd>Ctrl or Cmd + / − / 0</dd>
            <dt>History / reverse search</dt><dd>↑ ↓ · Ctrl R</dd>
            <dt>Complete / previous</dt><dd>Tab · Shift Tab</dd>
            <dt>Line start / end</dt><dd>Ctrl A · Ctrl E</dd>
            <dt>Cut before / after cursor</dt><dd>Ctrl U · Ctrl K</dd>
            <dt>Cut word / restore cut</dt><dd>Ctrl W · Ctrl Y</dd>
            <dt>Cancel line / clear</dt><dd>Ctrl C · Ctrl L</dd>
            <dt>Copy / paste</dt><dd>Ctrl Shift C / V</dd>
        </dl>
        <small>Workspace uses file commands. System uses the provider’s shortcuts. Browsers may reserve some keys.</small>
    </div>
</section>
