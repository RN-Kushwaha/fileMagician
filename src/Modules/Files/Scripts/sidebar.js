import { startSidebarResize } from '../../../Shared/Scripts/sidebarResize.js';
import { byId } from '../../../Shared/Scripts/api.js';
import { replaceWorkspacePanel } from '../../../Shared/Scripts/routes.js';

const aside = byId('explorer');
const explorer = document.createElement('div');
explorer.id = 'explorerContent';
explorer.setAttribute('role','tabpanel');
explorer.setAttribute('aria-labelledby','sidebarExplorer');
explorer.append(...aside.querySelectorAll(':scope > :is(.explorerSearch, #fileTree)'));
aside.append(explorer, byId('sourcePanel'));
const panels = {sidebarExplorer:explorer, sidebarSource:byId('sourcePanel'), sidebarBookmarks:byId('bookmarkPanel')};

export function switchSidebar(id) {
    aside.hidden = false;
    aside.classList.add('visible');
    byId('toggleExplorer').setAttribute('aria-expanded', 'true');
    for (const panel of new Set(Object.values(panels))) {
        if (panel !== panels[id] && !panel.hidden) {
            panel.hidden = true;
            panel.dispatchEvent(new Event('close'));
        }
    }
    panels[id].hidden = false;
    replaceWorkspacePanel({sidebarSource:'source', sidebarBookmarks:'bookmarks'}[id]);
    for (const key of Object.keys(panels)) {
        const tab = byId(key);
        tab.setAttribute('aria-selected', String(key === id));
        tab.tabIndex = key === id ? 0 : -1;
    }
}
const tabs = Object.keys(panels).map(byId);
aside.querySelector('.explorerTabs').addEventListener('keydown', event => {
    const index = tabs.indexOf(event.target);
    if (index < 0 || !['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
    event.preventDefault();
    const forward = (event.key === 'ArrowRight') !== (getComputedStyle(aside).direction === 'rtl');
    const next = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1
        : (index + (forward ? 1 : -1) + tabs.length) % tabs.length;
    tabs[next].click();
    tabs[next].focus();
});
byId('sourcePanel').querySelector('[data-close]').onclick = () => switchSidebar('sidebarExplorer');

startSidebarResize(aside);

for (const [buttonId, menuId] of [['projectContextButton', 'projectContextMenu'], ['explorerMore', 'explorerMoreMenu']]) {
    const trigger = byId(buttonId);
    const menu = byId(menuId);
    menu.addEventListener('beforetoggle', event => {
        if (event.newState !== 'open') return;
        const bounds = trigger.getBoundingClientRect();
        menu.style.top = bounds.bottom + 4 + 'px';
        menu.style.left = Math.max(4, Math.min(bounds.left, innerWidth - 235)) + 'px';
    });
    menu.addEventListener('click', event => {
        if (event.target.closest('a, button') && menu.matches(':popover-open')) menu.hidePopover();
    });
}
