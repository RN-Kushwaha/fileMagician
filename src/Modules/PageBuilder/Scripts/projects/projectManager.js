import { Check, Copy, Pencil, Trash2, X, createElement } from 'lucide';
import { byId } from '../../../../Shared/Scripts/api.js';
import { decide, showPanel } from '../../../../Shared/Scripts/panels.js';

export function mountProjectManager({siteId, load, open, manage}) {
    const trigger = byId('builderManageProjects');
    const panel = byId('builderProjectManager');
    const list = byId('builderManagedProjects');
    const search = byId('builderManagedProjectSearch');
    const status = byId('builderManagedProjectStatus');
    let projects = [];
    let editing;
    let busy = false;

    function notify(message = '') {
        status.textContent = message;
        status.hidden = !message;
    }

    function iconButton(label, icon, handler, className = '') {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'iconButton ' + className;
        button.title = label;
        button.setAttribute('aria-label',label);
        button.append(createElement(icon,{'aria-hidden':'true'}));
        button.onclick = handler;
        return button;
    }

    function findButton(id, action) {
        return [...list.children].find(row => row.dataset.project === id)?.querySelector('[data-action="' + action + '"]');
    }

    async function run(project, action, name) {
        if (busy) return;
        busy = true;
        list.inert = search.disabled = true;
        notify();
        try {
            const result = await manage(project.id,action,name);
            projects = result.projects;
            editing = undefined;
            if (action === 'rename' && search.value && !name.toLowerCase().includes(search.value.trim().toLowerCase())) search.value = '';
            render();
            if (action === 'delete') notify('Deleted ' + project.name + '.');
            else notify(action === 'rename' ? 'Renamed to ' + result.project.name + '.' : 'Created ' + result.project.name + '.');
        } catch (error) {
            notify(error.message);
        } finally {
            busy = false;
            list.inert = search.disabled = false;
            (editing ? list.querySelector('form input') : findButton(project.id,action))?.focus({preventScroll:true});
            if (!list.contains(document.activeElement)) search.focus({preventScroll:true});
        }
    }

    function rowFor(project) {
        const row = document.createElement('li');
        row.dataset.project = project.id;
        if (editing === project.id) {
            const form = document.createElement('form');
            form.className = 'toolbarControls';
            const name = document.createElement('input');
            name.value = project.name;
            name.required = true;
            name.maxLength = 120;
            name.setAttribute('aria-label','Project name');
            const save = iconButton('Save project name',Check,null);
            save.type = 'submit';
            const cancel = iconButton('Cancel rename',X,() => {
                editing = undefined;
                render();
                findButton(project.id,'rename')?.focus();
            });
            form.append(name,save,cancel);
            form.onsubmit = event => {
                event.preventDefault();
                const value = name.value.trim();
                if (value && value !== project.name) run(project,'rename',value);
                else cancel.click();
            };
            row.append(form);
            return row;
        }

        const link = document.createElement('button');
        link.type = 'button';
        link.className = 'builderManagedProjectName';
        link.textContent = project.name;
        link.title = project.name;
        link.onclick = () => open(project.id);
        if (project.id === siteId) link.setAttribute('aria-current','true');

        const rename = iconButton('Rename ' + project.name,Pencil,() => {
            editing = project.id;
            render();
            const name = list.querySelector('form input');
            name.focus();
            name.select();
        });
        const copy = iconButton('Duplicate ' + project.name,Copy,() => run(project,'duplicate'));
        const remove = iconButton('Delete ' + project.name,Trash2,async () => {
            if (!await decide('Permanently delete the “' + project.name + '” draft and its unsaved edits?',
                'Delete project',remove) || panel.hidden || panel.inert) return;
            await run(project,'delete');
        },'danger');
        rename.dataset.action = 'rename';
        copy.dataset.action = 'duplicate';
        row.append(link,rename,copy,remove);
        return row;
    }

    function render() {
        const query = search.value.trim().toLowerCase();
        const rows = projects.filter(project => project.name.toLowerCase().includes(query)).map(rowFor);
        if (!rows.length) {
            const empty = document.createElement('li');
            empty.className = 'inspectorHint';
            empty.textContent = query ? 'No matching projects.' : 'No named Builder projects yet.';
            rows.push(empty);
        }
        list.replaceChildren(...rows);
    }

    search.oninput = () => {
        editing = undefined;
        render();
    };
    trigger.onclick = async () => {
        if (busy) return;
        editing = undefined;
        search.value = '';
        list.replaceChildren();
        showPanel(panel,trigger);
        search.focus();
        notify('Loading projects…');
        busy = search.disabled = true;
        try {
            projects = await load();
            render();
            notify();
        } catch (error) {
            notify(error.message);
        } finally {
            busy = search.disabled = false;
            if (!panel.inert) search.focus();
        }
    };
}
