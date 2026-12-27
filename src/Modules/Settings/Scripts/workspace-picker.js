/** Browse one directory at a time with setup-code or signed-in authorization. */
import { ArrowUp, createElement, FolderClosed } from 'lucide';

export function startWorkspacePicker(picker) {
    const form = picker.closest('form');
    const setup = picker.dataset.workspacePicker === 'setup';
    const project = picker.dataset.workspacePicker === 'project';
    const mode = picker.querySelector('#workspaceMode');
    const value = picker.querySelector('#workspaceFolder');
    const choice = picker.querySelector('#workspaceFolderChoice');
    const browse = picker.querySelector('[data-browse-folders]');
    const browser = picker.querySelector('#workspaceFolderBrowser');
    const location = picker.querySelector('[data-folder-location]');
    const status = picker.querySelector('[data-folder-status]');
    const list = picker.querySelector('[data-folder-list]');
    const up = picker.querySelector('[data-folder-up]');
    const use = picker.querySelector('[data-use-folder]');
    const showHidden = picker.querySelector('[data-show-hidden-folders]');
    up.append(createElement(ArrowUp, {'aria-hidden':'true'}));
    let folder = '';
    let folders;
    let pending;

    function close() {
        pending?.abort();
        browser.hidden = true;
        browse.setAttribute('aria-expanded', 'false');
    }

    function renderFolders() {
        if (!folders) return;
        const visible = folders.filter(name => showHidden.checked || !name.startsWith('.'));
        status.textContent = visible.length ? '' : 'No subfolders.';
        list.replaceChildren();
        for (const name of visible) {
            const item = document.createElement('li');
            const button = document.createElement('button');
            button.type = 'button';
            const label = document.createElement('span');
            label.textContent = name;
            button.append(createElement(FolderClosed, {'aria-hidden':'true'}), label);
            button.onclick = () => load(folder ? folder + '/' + name : name);
            item.append(button);
            list.append(item);
        }
    }

    async function load(path) {
        pending?.abort();
        const controller = pending = new AbortController();
        folder = path;
        location.textContent = folder || picker.dataset.rootLabel;
        location.title = location.textContent;
        const body = new URLSearchParams({browseWorkspace:'1', workspaceFolder:path});
        if (setup) {
            body.set('token', form.elements.namedItem('token').value);
            const code = form.elements.namedItem('code');
            if (code) body.set('code', code.value);
        }
        folders = undefined;
        list.replaceChildren();
        up.disabled = use.disabled = true;
        status.textContent = 'Loading folders…';
        try {
            const response = await fetch(picker.dataset.folderUrl, {
                method:'POST', mode:'same-origin', body, signal:controller.signal,
                headers:setup ? {} : {'X-CSRF-Token':document.querySelector('meta[name="csrf-token"]').content},
            });
            if (controller.signal.aborted) return;
            if (response.redirected) throw new Error(setup ? 'Setup has ended.' : 'Sign in again to browse folders.');
            const result = await response.json().catch(() => null);
            if (!response.ok || !result?.folders) throw new Error(result?.error || 'Could not load folders.');
            if (controller.signal.aborted) return;
            up.disabled = folder === '';
            use.disabled = !project && folder === '';
            folders = result.folders;
            renderFolders();
        } catch (error) {
            if (controller.signal.aborted) return;
            status.textContent = error.message;
            up.disabled = path === '';
        }
    }

    browse.onclick = () => {
        if (!browser.hidden) return close();
        browser.hidden = false;
        browse.setAttribute('aria-expanded', 'true');
        location.textContent = '';
        load('');
    };
    showHidden.onchange = renderFolders;
    up.onclick = () => load(folder.split('/').slice(0, -1).join('/'));
    use.onclick = () => {
        value.value = project && folder === '' ? '.' : folder;
        if (choice) choice.textContent = folder;
        if (!setup && !project) {
            form.requestSubmit();
            return;
        }
        close();
        browse.focus();
    };
    if (mode) mode.onchange = close;
    form.addEventListener('submit', event => {
        if (mode?.value !== 'folder' || value.value) return;
        event.preventDefault();
        if (browser.hidden) browse.click();
        browse.focus();
    });
}

