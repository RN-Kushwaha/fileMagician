/** Start the Server page with the shared titlebar and Settings drawer. */
import { UserRound, LogOut, ExternalLink, X, createIcons } from 'lucide';
import { startProfile } from '../../Auth/profile.js';
import '../../Terminal/hosting.js';
import { routeUrl } from './routes.js';
import { mountSystemView, startSettingsDrawer } from './systemView.js';

createIcons({icons:{UserRound, LogOut, ExternalLink, X}});
startProfile();
if (document.getElementById('settingsDrawer')) startSettingsDrawer();
const sidebar = document.getElementById('systemSidebar');
const toggle = document.getElementById('toggleExplorer');
toggle.onclick = () => {
    sidebar.hidden = !sidebar.hidden;
    toggle.setAttribute('aria-expanded', String(!sidebar.hidden));
};
const legacyLink = [...sidebar.querySelectorAll('[data-system-view]')]
    .find(link => '#' + link.dataset.systemView === location.hash);
if (legacyLink && legacyLink.dataset.systemView !== document.body.dataset.systemView) {
    location.replace(legacyLink.href);
} else {
    const refresh = await mountSystemView(document.querySelector('.systemLayout'),
        node => location.assign(routeUrl('manager', {open:node.id})));
    if (refresh) document.getElementById('refreshHandler').onclick = event => {
        event.preventDefault();
        refresh();
    };
}
