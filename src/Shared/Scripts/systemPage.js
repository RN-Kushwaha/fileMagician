/** Common controls for standalone workspace pages. */
import { UserRound, LogOut, X, createIcons } from 'lucide';
import { startProfile } from '../../Modules/Auth/Scripts/profile.js';
import { startUpdates } from './updates.js';
import { startProjectNotes } from '../../Modules/Notes/Scripts/project-notes.js';
import { startSettingsDrawer } from './systemView.js';
import { startSidebarResize } from './sidebarResize.js';

export function startSystemPage(icons = {}) {
    createIcons({icons:{UserRound, LogOut, X,...icons}});
    startProfile();
    startUpdates();
    if (document.getElementById('settingsDrawer')) startSettingsDrawer();
    startProjectNotes();
    const toggle = document.getElementById('toggleExplorer');
    const sidebar = toggle && document.getElementById(toggle.getAttribute('aria-controls'));
    if (!sidebar) return;
    for (const group of sidebar.querySelectorAll('.sectionNav > button[aria-expanded]')) {
        group.onclick = () => group.setAttribute('aria-expanded', String(group.getAttribute('aria-expanded') !== 'true'));
    }

    toggle.onclick = () => {
        sidebar.hidden = !sidebar.hidden;
        toggle.setAttribute('aria-expanded', String(!sidebar.hidden));
    };
    if (sidebar.matches('.systemNav')) startSidebarResize(sidebar);
    return sidebar;
}
