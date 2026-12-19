import { startSidebarResize } from '../Shared/js/sidebarResize.js';
import { byId } from '../Shared/js/api.js';

const aside = byId('explorer');
const explorer = document.createElement('div');
explorer.id = 'explorerContent';
for (const node of [aside.querySelector('.explorerHeader'), aside.querySelector('.search'), byId('fileTree')]) explorer.append(node);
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
    for (const key of Object.keys(panels)) {
        byId(key).setAttribute('aria-selected', String(key === id));
    }
}
byId('sourcePanel').querySelector('[data-close]').onclick = () => switchSidebar('sidebarExplorer');

startSidebarResize(aside);
