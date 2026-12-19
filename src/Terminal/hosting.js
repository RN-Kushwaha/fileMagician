/** Maintain independently authenticated hosting links for this installation. */
import { showPanel, hidePanel } from '../Shared/js/panels.js';
import { byId } from '../Shared/js/api.js';
import { closeProfile } from '../Auth/profile.js';

const tools = ['database', 'terminal'];
const key = 'hosting:' + document.body.dataset.routeBase;
const dialog = byId('hosting');

function checkedUrl(value) {
    if (!value) return '';
    const url = new URL(value);
    const local = ['localhost','127.0.0.1','[::1]'].includes(url.hostname);
    if ((url.protocol !== 'https:' && !(local && url.protocol === 'http:')) || url.username || url.password) {
        throw new Error('Use an HTTPS or local HTTP URL without credentials.');
    }
    return url.href;
}

function links() {
    let urls = {};
    try { urls = JSON.parse(localStorage.getItem(key)) || {}; } catch { /* Ignore damaged settings. */ }
    for (const tool of tools) {
        const link = byId(tool + 'Link');
        let url = '';
        try { url = checkedUrl(urls[tool]); } catch { /* Reject unsafe stored protocols too. */ }
        byId(tool + 'Url').value = url;
        link.hidden = !url;
        if (url) link.href = url;
        else link.removeAttribute('href');
    }
}
links();
byId('configureTools').onclick = () => {
    const trigger = closeProfile();
    links();
    dialog.querySelector('[role=alert]').textContent = '';
    showPanel(dialog, trigger);
};
dialog.querySelector('form').onsubmit = event => {
    event.preventDefault();
    try {
        const urls = tools.map(tool => [tool, checkedUrl(byId(tool + 'Url').value)]);
        localStorage.setItem(key, JSON.stringify(Object.fromEntries(urls)));
        links();
        hidePanel(dialog);
    } catch (error) { dialog.querySelector('[role=alert]').textContent = error.message; }
};

