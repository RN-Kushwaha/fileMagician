import { copyText } from './clipboard.js';
import { localTable } from './listTable.js';
import { routeUrl } from './routes.js';
import { mountSystemView } from './systemView.js';
import { decide } from './panels.js';
import { startSystemPage } from './systemPage.js';

const sidebar = startSystemPage();
let refresh;
if (document.body.dataset.page === 'database') {
    const {startDatabase} = await import('../../Modules/Database/Scripts/database-workspace.js');
    refresh = startDatabase();
} else if (document.body.dataset.page === 'projects') {
    // Migrate bookmarks from the previous single-page project picker.
    if (location.hash === '#projectApproval' && !document.getElementById('projectApproval')) {
        const create = sidebar.querySelector('[data-create-project]');
        if (create) location.replace(create.href);
    } else if (location.hash) history.replaceState(history.state, '', location.pathname + location.search);
    for (const button of document.querySelectorAll('[data-remove-project]')) {
        button.onclick = async () => {
            if (await decide('Remove “' + button.dataset.removeProject + '” from Projects? Files stay on disk.', 'Remove project', button)) {
                button.form.requestSubmit();
            }
        };
    }
    const host = document.getElementById('projectList');
    if (host) {
        const projects = [...host.querySelectorAll('tr')].map(row => {
            const folder = row.querySelector('code');
            row.querySelector('.projectPath button').onclick = () => copyText(folder.title,'Project path copied.');
            return {row,name:row.querySelector('.projectName').textContent.trim(),
                root:folder.title,mode:row.querySelector('.projectMode').textContent};
        });
        const display = localTable({host,label:'Projects',filter:['mode','modes'],
            columns:[['Project','name',238,120],['Mode','mode',110,95],['Folder','root',290,120],['Actions',null,130,105]],
            render:project => project.row});
        display(projects);
    }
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
