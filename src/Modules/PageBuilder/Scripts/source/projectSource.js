import { ChevronRight, CodeXml, File, FileCode, Folder, Image, Video, createElement } from 'lucide';
import { byId } from '../../../../Shared/Scripts/api.js';
import { decide } from '../../../../Shared/Scripts/panels.js';
import { libraryMedia } from '../../../MediaLibrary/Scripts/mediaLibrary.js';
import { fileLimit, layoutFileHtml, layoutFileSource, layoutProjectFiles, listProjectFiles, projectFile,
    validProjectPath, writeLayoutFile } from '../export/projectFiles.js';
import { cleanSource, sourceLimit } from './sourceHtml.js';

export function mountProjectSource({site, currentPage, selectPage, editingRegion, remember, changed, setText, status, reset}) {
    const tree = byId('builderProjectFiles');
    const search = byId('builderFileSearch');
    const add = byId('builderAddSourceFile');
    const image = byId('builderSourceImage');
    const video = byId('builderSourceVideo');
    const form = byId('builderNewSourceFile');
    const pathField = form.querySelector('input');
    let path;
    let page;
    let editing = false;

    function select(next) {
        const model = site();
        const file = layoutProjectFiles(model).get(next);
        const target = file?.page ?? (file ? model.pages.find(item => item.layout === file.owner.id && !item.overrides?.[file.region])
            : model.pages.find(item => item.id + '.html' === next));
        const current = currentPage();
        const showingSharedFile = file && current.layout === file.owner.id && !current.overrides?.[file.region];
        if (target && target !== current && !showingSharedFile) selectPage(target.id,true);
        else if (file && editingRegion()) selectPage(current.id);
        page = currentPage();
        path = next;
        sync(true);
    }

    function sync(replace = false) {
        const model = site();
        const current = currentPage();
        const files = listProjectFiles(model);
        if (page !== current || !files.includes(path)) {
            page = current;
            path = page.id + '.html';
            replace = true;
        }
        if (fileList !== files.join('\n')) renderTree(files);
        for (const control of tree.querySelectorAll('[data-path]')) {
            if (control.dataset.path === path) {
                control.setAttribute('aria-current','true');
                if (replace) {
                    for (let folder = control.closest('details'); folder; folder = folder.parentElement.closest('details')) {
                        folder.open = true;
                    }
                }
            } else control.removeAttribute('aria-current');
        }
        const asset = libraryMedia(path);
        const picture = (asset?.video ? null : asset)
            ?? (model.images?.[path] ? {src:model.images[path],alt:''} : null);
        image.hidden = !picture;
        if (picture) { image.src = picture.src; image.alt = picture.alt; }
        const isVideo = !!asset?.video;
        video.hidden = !isVideo;
        if (isVideo && video.getAttribute('src') !== asset.src) video.src = asset.src;
        if (!isVideo && !video.paused) video.pause();
        const isMedia = !!picture || isVideo;
        byId('builderSourceEditor').hidden = isMedia;
        byId('builderSourceLabel').textContent = path;
        const partial = layoutProjectFiles(model).get(path);
        reset.hidden = partial ? layoutFileSource(partial) === undefined : !Object.hasOwn(model.files ?? {},path);
        reset.title = path.endsWith('.html') ? 'Restore generated HTML' : 'Restore generated source';
        reset.setAttribute('aria-label',reset.title);
        if (replace) {
            editing = false;
            setText(isMedia ? '' : partial ? layoutFileHtml(partial) : projectFile(model,path),path.split('.').at(-1),isMedia);
            status.textContent = isMedia ? (isVideo ? 'Video asset' : 'Image asset') : path.endsWith('.js') ? 'JavaScript runs in the exported site.'
                : partial ? (partial.page ? 'Page override. Only this page uses these edits.' : 'Shared HTML. Edits apply to pages that use this region.')
                : 'Changes update the preview and are included in the site ZIP.';
        }
    }

    let fileList = '';
    const openFolders = new Set(['css','js','layouts','overrides']);
    function renderTree(files) {
        fileList = files.join('\n');
        const query = search.value.trim().toLowerCase();
        const hadFocus = tree.contains(document.activeElement);
        const position = tree.scrollTop;
        const folders = new Map();
        const root = document.createElement('ul');
        function folderList(path,parent) {
            const existing = folders.get(path);
            if (existing) return existing;
            const row = document.createElement('li');
            const details = document.createElement('details');
            const summary = document.createElement('summary');
            const label = document.createElement('span');
            const children = document.createElement('ul');
            label.textContent = path.split('/').at(-1);
            details.open = !!query || openFolders.has(path);
            details.ontoggle = () => {
                if (query) return;
                if (details.open) openFolders.add(path);
                else openFolders.delete(path);
            };
            summary.append(createElement(ChevronRight,{'aria-hidden':'true'}),createElement(Folder,{'aria-hidden':'true'}),label);
            details.append(summary,children);
            row.append(details);
            parent.append(row);
            folders.set(path,children);
            return children;
        }
        for (const file of files.filter(name => name.toLowerCase().includes(query))) {
            const segments = file.split('/');
            const name = segments.pop();
            const parent = segments.reduce((list,_segment,index) => folderList(segments.slice(0,index + 1).join('/'),list),root);
            const row = document.createElement('li');
            const control = document.createElement('button');
            const label = document.createElement('span');
            const icon = file.startsWith('video/') ? Video : file.startsWith('img/') ? Image
                : ({html:CodeXml,css:FileCode,js:FileCode})[name.split('.').at(-1)] ?? File;
            control.type = 'button';
            control.dataset.path = file;
            control.title = file;
            control.setAttribute('aria-label',file);
            if (file === path) control.setAttribute('aria-current','true');
            label.textContent = name;
            control.append(createElement(icon,{'aria-hidden':'true'}),label);
            control.onclick = () => select(file);
            row.append(control);
            parent.append(row);
        }
        if (root.childElementCount) tree.replaceChildren(root);
        else {
            const empty = document.createElement('p');
            empty.textContent = 'No matching files.';
            tree.replaceChildren(empty);
        }
        tree.scrollTop = position;
        if (hadFocus) tree.querySelector('[aria-current]')?.focus({preventScroll:true});
    }
    search.oninput = () => {
        renderTree(listProjectFiles(site()));
        tree.scrollTop = 0;
    };
    add.onclick = () => {
        form.hidden = !form.hidden;
        add.setAttribute('aria-expanded',String(!form.hidden));
        if (!form.hidden) pathField.focus();
    };

    form.onsubmit = event => {
        event.preventDefault();
        const model = site();
        const name = pathField.value.trim();
        if (!/^(css\/.+\.css|js\/.+\.js)$/.test(name) || !validProjectPath(name,model.pages)
            || listProjectFiles(model).includes(name) || Object.keys(model.files ?? {}).length >= 96) {
            status.textContent = 'Enter a unique CSS or JavaScript path, such as css/custom.css.';
            return;
        }
        remember();
        (model.files ??= {})[name] = '';
        form.hidden = true;
        add.setAttribute('aria-expanded','false');
        pathField.value = '';
        if (search.value) { search.value = ''; renderTree(listProjectFiles(model)); }
        select(name);
        tree.querySelector('[aria-current]')?.focus({preventScroll:true});
        changed();
    };

    return {
        sync,select,
        blur() { editing = false; },
        input(value) {
            const model = site();
            const partial = layoutProjectFiles(model).get(path);
            const limit = partial ? sourceLimit : fileLimit;
            if (value.length > limit) {
                status.textContent = 'This source file exceeds the ' + limit.toLocaleString('en') + '-character limit.';
                return;
            }
            if (value === (partial ? layoutFileHtml(partial) : projectFile(model,path))) return;
            const cleaned = partial && cleanSource(value);
            if (cleaned && cleaned.html.length > limit) {
                status.textContent = 'This HTML fragment exceeds the 32,000-character limit.';
                return;
            }
            if (!editing) remember();
            editing = true;
            if (partial) writeLayoutFile(partial,cleaned.html);
            else (model.files ??= {})[path] = value;
            reset.hidden = false;
            status.textContent = cleaned?.filtered ? 'Unsupported tags or attributes were removed from the preview and draft.'
                : path.endsWith('.js') ? 'JavaScript runs in the exported site.' : 'Edits update the project preview.';
            changed();
        },
        async restore() {
            const restored = path;
            const model = site();
            const partial = layoutProjectFiles(model).get(restored);
            if (!await decide('Discard the edits to ' + restored + '?',restored.endsWith('.html') ? 'Restore generated HTML' : 'Restore file',reset)
                || model !== site() || restored !== path) return;
            remember();
            if (partial) writeLayoutFile(partial);
            else if (model.files) {
                delete model.files[restored];
                if (!Object.keys(model.files).length) delete model.files;
            }
            sync(true);
            changed();
        },
    };
}
