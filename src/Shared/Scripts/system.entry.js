/** Start standalone workspace pages with the shared titlebar and Settings drawer. */
import { UserRound, LogOut, X, createIcons } from 'lucide';
import { startProfile } from '../../Modules/Auth/Scripts/profile.js';
import { startProjectNotes } from '../../Modules/Notes/Scripts/project-notes.js';
import { routeUrl } from './routes.js';
import { mountSystemView, startSettingsDrawer } from './systemView.js';

createIcons({icons:{UserRound, LogOut, X}});
startProfile();
if (document.getElementById('settingsDrawer')) startSettingsDrawer();
startProjectNotes();
const toggle = document.getElementById('toggleExplorer');
const sidebar = toggle && document.getElementById(toggle.getAttribute('aria-controls'));
if (sidebar) {
    toggle.onclick = () => {
        sidebar.hidden = !sidebar.hidden;
        toggle.setAttribute('aria-expanded', String(!sidebar.hidden));
    };
}
let refresh;
if (document.body.dataset.page === 'database') {
    const {startDatabase} = await import('../../Modules/Database/Scripts/database-workspace.js');
    refresh = startDatabase();
} else if (sidebar) {
    const legacyLink = [...sidebar.querySelectorAll('[data-system-view]')]
        .find(link => '#' + link.dataset.systemView === location.hash);
    if (legacyLink && legacyLink.dataset.systemView !== document.body.dataset.systemView) location.replace(legacyLink.href);
    else refresh = await mountSystemView(document.querySelector('.systemLayout'), node => location.assign(routeUrl('manager', {open:node.id})));
}
if (refresh) document.getElementById('refreshHandler').onclick = event => {
    event.preventDefault();
    refresh();
};
