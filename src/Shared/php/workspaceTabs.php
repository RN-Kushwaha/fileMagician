<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<nav class="sidebarTabs" aria-label="Workspace tools">
    <?php if ($standalonePage): ?>
        <a id="sidebarExplorer" href="<?= htmlspecialchars(routeUrl('manager')) ?>" aria-label="Explorer" title="Explorer"><?= titlebarIcon('folder-tree') ?></a>
        <a id="sidebarSource" href="<?= htmlspecialchars(routeUrl('manager', ['panel'=>'source'])) ?>" aria-label="Source control" title="Source control"><?= titlebarIcon('git-branch') ?></a>
        <a id="sidebarBookmarks" href="<?= htmlspecialchars(routeUrl('manager', ['panel'=>'bookmarks'])) ?>" aria-label="Bookmarks" title="Bookmarks"><?= titlebarIcon('bookmark') ?></a>
    <?php else: ?>
        <div role="tablist" aria-label="Sidebar sections">
            <button id="sidebarExplorer" role="tab" aria-selected="true" aria-label="Explorer" title="Explorer"><?= titlebarIcon('folder-tree') ?></button>
            <button id="sidebarSource" role="tab" aria-selected="false" aria-label="Source control" title="Source control"><?= titlebarIcon('git-branch') ?></button>
            <button id="sidebarBookmarks" role="tab" aria-selected="false" aria-label="Bookmarks" title="Bookmarks" aria-controls="bookmarkPanel"><?= titlebarIcon('bookmark') ?></button>
        </div>
    <?php endif ?>
    <button type="button" id="sidebarMore" popovertarget="sidebarOverflow" title="More workspace tools" aria-label="More workspace tools" hidden><?= titlebarIcon('ellipsis') ?></button>
    <div id="sidebarOverflow" class="menu sidebarOverflow" popover aria-label="More workspace tools"></div>
    <button type="button" id="settingsHandler" aria-controls="settingsDrawer" aria-expanded="false"
            aria-label="Settings" title="Settings"><?= titlebarIcon('settings') ?><span>Settings</span></button>
    <a id="sidebarServer" href="<?= htmlspecialchars(routeUrl('server')) ?>"
       <?= $standalonePage === 'server' ? 'aria-current="page"' : (!$standalonePage ? 'target="_blank" rel="noopener"' : '') ?> aria-label="Server" title="<?= $standalonePage ? 'Server' : 'Server (opens in a new tab)' ?>"><?= titlebarIcon('server') ?><span>Server</span></a>
    <?php if ($standalonePage): ?>
        <a id="consoleButton" href="<?= htmlspecialchars(routeUrl('manager', ['panel'=>'terminal'])) ?>" aria-label="Terminal" title="Terminal"><?= titlebarIcon('terminal') ?><span>Terminal</span></a>
    <?php else: ?>
        <button id="consoleButton" title="Terminal" aria-label="Terminal" aria-expanded="false" aria-controls="console"><?= titlebarIcon('terminal') ?><span>Terminal</span></button>
    <?php endif ?>
</nav>
