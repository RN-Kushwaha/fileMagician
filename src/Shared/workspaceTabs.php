<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
$standalonePage = $page ?? '';
?>
<nav class="sidebarTabs" aria-label="Workspace tools">
    <?php if ($standalonePage): ?>
        <a id="sidebarExplorer" href="<?= htmlspecialchars(routeUrl('manager')) ?>" aria-label="Explorer" title="Explorer"><i data-lucide="folder-tree"></i></a>
        <a id="sidebarSource" href="<?= htmlspecialchars(routeUrl('manager', ['panel'=>'source'])) ?>" aria-label="Source control" title="Source control"><i data-lucide="git-branch"></i></a>
        <a id="sidebarBookmarks" href="<?= htmlspecialchars(routeUrl('manager', ['panel'=>'bookmarks'])) ?>" aria-label="Bookmarks" title="Bookmarks"><i data-lucide="bookmark"></i></a>
    <?php else: ?>
        <div role="tablist" aria-label="Sidebar sections">
            <button id="sidebarExplorer" role="tab" aria-selected="true" aria-label="Explorer" title="Explorer"><i data-lucide="folder-tree"></i></button>
            <button id="sidebarSource" role="tab" aria-selected="false" aria-label="Source control" title="Source control"><i data-lucide="git-branch"></i></button>
            <button id="sidebarBookmarks" role="tab" aria-selected="false" aria-label="Bookmarks" title="Bookmarks" aria-controls="bookmarkPanel"><i data-lucide="bookmark"></i></button>
        </div>
        <button type="button" id="sidebarMore" popovertarget="sidebarOverflow" title="More workspace tools" aria-label="More workspace tools"><i data-lucide="ellipsis"></i></button>
        <div id="sidebarOverflow" class="menu sidebarOverflow" popover aria-label="More workspace tools"></div>
    <?php endif ?>
    <a id="settingsHandler" data-workspace-page href="<?= htmlspecialchars(routeUrl('settings')) ?>" <?= $standalonePage === 'settings' ? 'aria-current="page"' : '' ?> aria-label="Settings" title="Settings"><i data-lucide="settings"></i><span>Settings</span></a>
    <a id="sidebarServer" data-workspace-page href="<?= htmlspecialchars(routeUrl('server')) ?>" <?= $standalonePage === 'server' ? 'aria-current="page"' : '' ?> aria-label="Server" title="Server"><i data-lucide="server"></i><span>Server</span></a>
    <?php if ($standalonePage): ?>
        <a id="consoleButton" href="<?= htmlspecialchars(routeUrl('manager', ['panel'=>'terminal'])) ?>" aria-label="Terminal" title="Terminal"><i data-lucide="terminal"></i></a>
    <?php else: ?>
        <button id="consoleButton" title="Terminal" aria-label="Terminal" aria-expanded="false" aria-controls="console"><i data-lucide="terminal"></i><span>Terminal</span></button>
    <?php endif ?>
</nav>
