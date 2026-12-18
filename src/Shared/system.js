import { startSidebarResize } from './sidebarResize.js';
/** Start only the controls needed by the current standalone page. */
import { UserRound, LogOut, ExternalLink, PanelLeft, FolderTree, GitBranch, Bookmark, Settings, Server, Terminal, Copy, createIcons, Search, CalendarRange, RotateCcw, RefreshCw } from 'lucide';
import { startProfile } from '../Auth/profile.js';
import '../Terminal/hosting.js';
import { routeUrl } from './routes.js';
import { copyText } from './clipboard.js';
import { dateTimeLabel } from './datetime.js';

createIcons({icons:{UserRound, LogOut, ExternalLink, PanelLeft, FolderTree, GitBranch, Bookmark, Settings, Server, Terminal, Copy, Search, CalendarRange, RotateCcw, RefreshCw}});
startProfile();
const sidebar = document.getElementById('systemSidebar');
startSidebarResize(sidebar);
const toggle = document.getElementById('toggleExplorer');
toggle.onclick = () => {
    sidebar.hidden = !sidebar.hidden;
    toggle.setAttribute('aria-expanded', String(!sidebar.hidden));
};
const sectionLink = document.querySelector('.systemNav a[aria-current]');
if (sectionLink && matchMedia('(max-width: 720px)').matches) {
    sectionLink.scrollIntoView({block:'nearest', inline:'nearest', behavior:'instant'});
}
const activityPanel = document.getElementById('activity');
const legacyLink = [...document.querySelectorAll('.systemNav [data-system-view]')]
    .find(link => '#' + link.dataset.systemView === location.hash);
if (legacyLink && legacyLink.dataset.systemView !== document.body.dataset.systemView) {
    location.replace(legacyLink.href);
} else if (activityPanel) {
    const {startActivity} = await import('../Storage/activity.js');
    const refresh = startActivity(node => {
        if (window.parent === window) location.assign(routeUrl('manager', {open:node.id}));
        else window.parent.postMessage({type:'filemagician-open-path', node}, location.origin);
    });
    document.getElementById('refreshHandler').onclick = event => {
        event.preventDefault();
        refresh();
    };
} else if (document.body.dataset.page === 'settings') {
    const {startSettings} = await import('../Settings/settings.js');
    startSettings();
}

const copyBuildInfo = document.getElementById('copyBuildInfo');
if (copyBuildInfo) copyBuildInfo.onclick = () => {
    const {version, buildId, verification} = copyBuildInfo.dataset;
    copyText(['fileMagician version: ' + version, 'Build ID: ' + buildId, 'Verification: ' + verification].join('\n'), 'Build information copied.');
};

const serverTime = document.getElementById('serverTime');
if (serverTime) dateTimeLabel(serverTime, serverTime.dataset.serverTime, '', ' ' + serverTime.dataset.serverZone, serverTime.dataset.serverZone);
