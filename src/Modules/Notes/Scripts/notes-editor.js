import { byId, request } from '../../../Shared/Scripts/api.js';
import { decide, hidePanel, showPanel } from '../../../Shared/Scripts/panels.js';
import { routeUrl } from '../../../Shared/Scripts/routes.js';
import { indexNote, noteMetadata, readNotebook, writeNotebook } from './notebook.js';
import { notesList } from './notes-list.js';
import { downloadCopy } from '../../../Shared/Scripts/shared.js';
import { noteUrl, noteVideoEmbed, plainNote, readNote, sanitizeNote, storeNote } from './notes-format.js';
import { prepareNotesToolbar } from './notes-toolbar.js';
import { noteFields } from './notes-tags.js';
import notesCss from '../Styles/notes.css?inline';

const notesStyles = new CSSStyleSheet();
notesStyles.replaceSync(notesCss);
document.adoptedStyleSheets.push(notesStyles);

function attachDeleteConfirmation(popover, button, dismiss) {
    popover.id = 'noteDeleteConfirmation';
    popover.classList.add('noteConfirmation');
    popover.setAttribute('role', 'dialog');
    button.setAttribute('aria-controls', popover.id);
    button.setAttribute('aria-expanded', 'true');
    const scroller = button.closest('#notesList, #notesDocument');
    function place(event) {
        const box = button.getBoundingClientRect();
        const x = box.left + box.width / 2;
        const y = box.top + box.height / 2;
        const bounds = scroller.getBoundingClientRect();
        if (event && (!box.width || y < bounds.top || y > bounds.bottom)) return dismiss();
        const width = popover.offsetWidth;
        const gap = 12;
        if (box.right + gap + width <= innerWidth - 8) {
            // Keep the sidebar row and its neighbours unobstructed.
            popover.style.removeProperty('--room');
            const height = popover.offsetHeight;
            const top = Math.max(8, Math.min(y - height / 2, innerHeight - height - 8));
            popover.dataset.side = 'right';
            popover.style.left = box.right + gap + 'px';
            popover.style.top = top + 'px';
            popover.style.setProperty('--arrow', y - top - popover.clientTop + 'px');
        } else {
            const left = Math.max(8, Math.min(x - width / 2, innerWidth - width - 8));
            const below = innerHeight - box.bottom - gap - 8;
            const above = box.top - gap - 8;
            popover.style.setProperty('--room', Math.max(above, below) + 'px');
            const height = popover.offsetHeight;
            const flip = height > below && above > below;
            popover.dataset.side = flip ? 'above' : 'below';
            popover.style.left = left + 'px';
            popover.style.top = (flip ? box.top - gap - height : box.bottom + gap) + 'px';
            popover.style.setProperty('--arrow', x - left - popover.clientLeft + 'px');
        }
    }
    place();
    scroller.addEventListener('scroll', place);
    window.addEventListener('resize', place);
    return () => {
        scroller.removeEventListener('scroll', place);
        window.removeEventListener('resize', place);
        button.removeAttribute('aria-expanded');
        button.removeAttribute('aria-controls');
        popover.removeAttribute('id');
    };
}

export function prepareNotes() {
    const panel = byId('notesPanel');
    if (!panel) return;
    prepareNotesToolbar();
    const fields = noteFields(queueSave);
    const editor = byId('projectNotes');
    const status = byId('notesStatus');
    const retry = byId('notesRetry');
    const reload = byId('notesReload');
    const files = byId('notesFiles');
    const html = byId('notesHtml');
    const json = byId('notesJson');
    const format = byId('notesFormat');
    const importButton = byId('notesImport');
    const importFile = byId('notesImportFile');
    const trigger = byId('sidebarNotes');
    const scopePicker = byId('notesScope');
    const saveButton = byId('notesSave');
    const urlForm = byId('notesLinkForm');
    const urlInput = urlForm.elements.namedItem('url');
    const imageFile = byId('notesImageFile');
    const preview = byId('notesVideoPreview');
    const playerFrame = preview.querySelector('iframe');
    const closeVideo = byId('notesCloseVideo');
    const openVideo = byId('notesOpenVideo');
    const formatButtons = [...format.querySelectorAll('[data-command]')];
    let scope = scopePicker?.value ?? 'account';
    const notesUrl = target => routeUrl('notes', {scope:target});
    const projectName = panel.dataset.projectName;
    const notebookName = () => scope === 'project' ? projectName : 'Account notes';
    const titleInput = byId('noteTitle');
    const add = byId('notesNew');
    const done = byId('notesDone');
    const remove = byId('notesDelete');
    const workspace = byId('notesWorkspace');
    const filters = byId('notesFilters');
    const showList = notesList({
        onSelect:display, onBack:stopMedia, onEdit:edit, onDelete:deleteNote, onPin:togglePin,
    });
    let notes = [];
    let revision;
    let current;
    let draft;
    let timer;
    let busy = false;
    let conflict = false;
    let selection;
    let mediaTrigger;

    function closePreview() {
        preview.hidden = true;
        playerFrame.removeAttribute('src');
    }

    function stopMedia() {
        closePreview();
        editor.querySelectorAll('video').forEach(video => video.pause());
    }

    function dirty() {
        return !!draft && (editor.innerHTML !== draft.markup || titleInput.value !== draft.title || fields.snapshot() !== draft.labels);
    }

    function updateWarning() {
        const changed = dirty();
        panel.toggleAttribute('data-unsaved', changed || busy && !!draft);
        saveButton.disabled = busy || conflict || !changed;
        add.disabled = busy || !revision;
        done.disabled = retry.disabled = reload.disabled = busy;
        if (scopePicker) scopePicker.disabled = busy;
    }

    function setBusy(pending, lockView = true) {
        busy = pending;
        workspace.inert = filters.inert = pending && lockView;
        updateWarning();
    }

    function display(note, editing = false) {
        if (note && note === current && !editing && !draft) return;
        clearTimeout(timer);
        closeUrlForm();
        closePreview();
        selection = undefined;
        current = note;
        byId('notesLibrary').hidden = byId('notesReading').hidden = add.hidden = editing;
        byId('notesDetails').hidden = format.hidden = format.inert = !editing;
        saveButton.hidden = importButton.hidden = done.hidden = !editing;
        (editing ? titleInput : byId('notesUpdated')).after(files);
        for (const button of formatButtons) {
            if (button.hasAttribute('aria-pressed')) button.setAttribute('aria-pressed', String(button.dataset.block === 'p'));
        }
        fields.set(note);
        byId('notesHeading').textContent = note?.label ?? '';
        titleInput.value = note?.title ?? '';
        editor.contentEditable = String(editing);
        editor.setAttribute('role', editing ? 'textbox' : 'article');
        editor.setAttribute('aria-label', editing ? 'Note content' : note?.label ?? 'Note');
        if (editing) editor.setAttribute('aria-multiline', 'true');
        else editor.removeAttribute('aria-multiline');
        editor.tabIndex = 0;
        editor.innerHTML = note ? readNote(note.text) : '';
        editor.scrollTop = 0;
        draft = editing ? {markup:editor.innerHTML, title:titleInput.value, labels:fields.snapshot()} : null;
        updateWarning();
    }

    function edit(note) {
        retry.hidden = true;
        filters.hidden = byId('notesEmpty').hidden = true;
        workspace.hidden = false;
        display(note, true);
        status.textContent = note ? 'Saved privately' : 'Changes save automatically';
        if (note) editor.focus();
        else titleInput.focus();
    }

    async function load(target = scope) {
        if (busy) return;
        clearTimeout(timer);
        setBusy(true);
        retry.hidden = true;
        status.textContent = 'Loading notes…';
        try {
            const saved = await request(notesUrl(target));
            notes = readNotebook(saved.text);
            revision = saved.revision;
            scope = target;
            conflict = false;
            reload.hidden = true;
            showList(notes, null, true);
            status.textContent = '';
        } catch (error) {
            status.textContent = error.message;
            retry.hidden = !!draft;
        } finally {
            if (scopePicker) {
                scopePicker.value = scope;
                scopePicker.title = scopePicker.selectedOptions[0].textContent;
            }
            setBusy(false);
        }
    }

    async function persist(entries) {
        const text = writeNotebook(entries);
        const saved = await request(notesUrl(scope), {text, revision});
        revision = saved.revision;
        notes = entries;
        status.textContent = 'Saved privately';
    }

    function withDraft(title, text, metadata = fields.metadata()) {
        const note = {title, text, updated:Date.now(), ...metadata, pinned:current?.pinned === true};
        return [note, ...notes.filter(entry => entry !== current)];
    }

    async function save(leaving = false) {
        clearTimeout(timer);
        if (busy || conflict || !draft) return;
        retry.hidden = true;
        if (!dirty()) {
            status.textContent = 'Saved privately';
            updateWarning();
            return;
        }
        setBusy(true, leaving);
        status.textContent = 'Saving…';
        try {
            const markup = editor.innerHTML;
            const title = titleInput.value;
            const labels = fields.snapshot();
            if (!current && !title.trim() && !editor.textContent.trim() && !editor.querySelector('img,video,table')) {
                Object.assign(draft, {markup, title, labels});
                status.textContent = 'Changes save automatically';
                return;
            }
            const entries = withDraft(title, storeNote(markup));
            entries[0] = indexNote(entries[0]);
            await persist(entries);
            current = entries[0];
            Object.assign(draft, {markup, title, labels});
            if (dirty()) queueSave();
        } catch (error) {
            conflict = error.status === 409;
            reload.hidden = !conflict;
            retry.hidden = conflict;
            status.textContent = error.message;
        } finally {
            setBusy(false);
        }
    }

    async function finishEditing() {
        if (busy) return false;
        if (dirty() && !conflict) await save(true);
        if (dirty() && !await decide('Discard unsaved changes to this note?', 'Discard edits', done)) return false;
        clearTimeout(timer);
        retry.hidden = true;
        if (conflict) {
            await load();
            return !conflict;
        }
        showList(notes, current);
        status.textContent = '';
        return true;
    }

    add.onclick = () => edit(null);
    byId('notesEdit').onclick = () => edit(current);
    done.onclick = async () => {
        if (await finishEditing() && panel.hasAttribute('open')) {
            if (current) {
                panel.setAttribute('data-detail', '');
                byId('notesEdit').focus();
            } else add.focus();
        }
    };
    remove.onclick = () => deleteNote(current, remove);

    async function deleteNote(note, button) {
        const message = 'Permanently delete “' + note.label + '”?';
        if (!await decide(message, 'Delete note', button, {attach:attachDeleteConfirmation})) return;
        await changeNote(note, null, button);
    }

    function togglePin(note, button) {
        return changeNote(note, {...note, pinned:!note.pinned}, button);
    }

    // A sidebar action can target a different note from the one being read.
    async function changeNote(note, replacement, button) {
        if (busy || draft || !notes.includes(note) || !button.isConnected) return;
        const entries = replacement
            ? notes.map(entry => entry === note ? replacement : entry)
            : notes.filter(entry => entry !== note);
        setBusy(true);
        status.textContent = replacement ? 'Saving…' : 'Deleting…';
        try {
            await persist(entries);
            if (current === note) current = replacement;
            showList(notes, current);
            const notice = document.createTextNode(!replacement ? 'Note deleted' : replacement.pinned ? 'Note pinned' : 'Note unpinned');
            status.replaceChildren(notice);
            setTimeout(() => notice.remove(), 3000);
            retry.hidden = reload.hidden = true;
            return replacement;
        } catch (error) {
            status.textContent = error.message;
            reload.hidden = error.status !== 409;
        } finally {
            setBusy(false);
            if (panel.hasAttribute('open')) {
                if (button.isConnected && button.offsetWidth) button.focus();
                else if (!replacement) (byId('notesList').querySelector('[aria-current]') ?? add).focus();
            }
        }
    }
    if (scopePicker) scopePicker.onchange = async () => {
        const target = scopePicker.value;
        scopePicker.value = scope;
        if (busy || target === scope) return;
        if (draft && !await finishEditing()) return;
        await load(target);
    };

    function queueSave() {
        updateWarning();
        if (conflict) return;
        clearTimeout(timer);
        status.textContent = 'Unsaved changes';
        timer = setTimeout(save, 500);
    }

    const toggle = () => {
        if (panel.hasAttribute('open')) { hidePanel(panel); return; }
        showPanel(panel, trigger);
        trigger.setAttribute('aria-expanded', 'true');
        if (!dirty() && !busy) load();
    };
    panel.addEventListener('closing', () => {
        trigger.setAttribute('aria-expanded', 'false');
        closeUrlForm();
        stopMedia();
        if (dirty()) save();
    });
    titleInput.oninput = editor.oninput = queueSave;
    function playVideo(event) {
        const link = event.target.closest('a.noteVideo');
        if (!link) return;
        const embed = noteVideoEmbed(link.href);
        if (!embed) return;
        event.preventDefault();
        openVideo.href = link.href;
        playerFrame.title = embed.name + ' video preview';
        playerFrame.src = embed.src;
        preview.hidden = false;
        closeVideo.focus();
    }
    editor.onclick = playVideo;
    closeVideo.onclick = () => {
        closePreview();
        if (!restoreSelection()) editor.focus();
    };
    editor.onkeydown = event => {
        if (event.key === 'Enter' && event.target !== editor) playVideo(event);
    };
    panel.addEventListener('keydown', event => {
        if (draft && (event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
            event.preventDefault();
            save();
        }
    });

    function restoreSelection() {
        if (!panel.hasAttribute('open') || editor.contentEditable !== 'true') return false;
        editor.focus();
        if (selection && editor.contains(selection.commonAncestorContainer)) {
            const active = getSelection();
            active.removeAllRanges();
            active.addRange(selection);
        }
        return true;
    }

    function command(action, value) {
        if (!restoreSelection()) return;
        document.execCommand(action, false, value);
        queueSave();
    }

    document.addEventListener('selectionchange', () => {
        if (!draft || !panel.hasAttribute('open')) return;
        const active = getSelection();
        if (!active.rangeCount || !editor.contains(active.anchorNode) || !editor.contains(active.focusNode)) return;
        selection = active.getRangeAt(0).cloneRange();
        const element = active.anchorNode.nodeType === Node.TEXT_NODE ? active.anchorNode.parentElement : active.anchorNode;
        const tag = element.closest('h2,h3,h4,blockquote,pre')?.localName || 'p';
        for (const button of formatButtons) {
            if (!button.hasAttribute('aria-pressed')) continue;
            const pressed = button.dataset.block ? button.dataset.block === tag : document.queryCommandState(button.dataset.command);
            button.setAttribute('aria-pressed', String(pressed));
        }
    });

    async function insertImage(file) {
        const editing = draft;
        try {
            if (!/^image\/(png|jpeg|webp|gif)$/.test(file.type) || file.size > 8388608) {
                throw new Error('Choose a PNG, JPEG, WebP, or GIF image under 8 MiB.');
            }
            const bitmap = await createImageBitmap(file);
            const canvas = document.createElement('canvas');
            try {
                const scale = Math.min(1, 1400 / Math.max(bitmap.width, bitmap.height));
                canvas.width = Math.max(1, Math.round(bitmap.width * scale));
                canvas.height = Math.max(1, Math.round(bitmap.height * scale));
                canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            } finally { bitmap.close(); }
            if (editing !== draft || editor.contentEditable !== 'true') return;
            const image = document.createElement('img');
            image.src = canvas.toDataURL('image/webp', 0.8);
            image.alt = file.name === 'image.png' ? 'Pasted image' : file.name;
            writeNotebook(withDraft(titleInput.value, storeNote(editor.innerHTML) + image.outerHTML));
            command('insertHTML', image.outerHTML);
        } catch (error) {
            status.textContent = error.message;
        }
    }

    editor.onpaste = event => {
        if (!draft) return;
        event.preventDefault();
        const clipboard = event.clipboardData;
        const image = [...clipboard.files].find(file => file.type.startsWith('image/'));
        if (image) { insertImage(image); return; }
        const markup = clipboard.getData('text/html');
        if (markup) document.execCommand('insertHTML', false, sanitizeNote(markup).innerHTML);
        else document.execCommand('insertText', false, clipboard.getData('text/plain'));
    };
    editor.ondrop = event => event.preventDefault();
    for (const button of formatButtons) {
        button.onpointerdown = event => event.preventDefault();
        button.onclick = () => command(button.dataset.command, button.dataset.block);
    }
    byId('notesAddTable').onclick = () => command('insertHTML',
        '<table><thead><tr><th>Heading</th><th>Heading</th></tr></thead><tbody><tr><td><br></td><td><br></td></tr><tr><td><br></td><td><br></td></tr></tbody></table><p><br></p>');
    byId('notesAddColumns').onclick = () => command('insertHTML',
        '<div class="noteColumns"><div><p>First column</p></div><div><p>Second column</p></div></div><p><br></p>');
    byId('notesAddImage').onclick = () => imageFile.click();
    imageFile.onchange = () => {
        const file = imageFile.files[0];
        imageFile.value = '';
        if (file) insertImage(file);
    };
    function closeUrlForm() {
        urlForm.hidden = true;
        mediaTrigger?.setAttribute('aria-expanded', 'false');
        mediaTrigger = undefined;
    }
    function openUrlForm(button, video) {
        closeUrlForm();
        mediaTrigger = button;
        button.setAttribute('aria-expanded', 'true');
        urlForm.hidden = false;
        urlInput.value = '';
        urlInput.placeholder = video ? 'HTTPS video or watch URL' : 'https://example.com';
        const insert = byId('notesInsertUrl');
        insert.title = video ? 'Insert video' : 'Insert link';
        insert.setAttribute('aria-label', insert.title);
        urlInput.focus();
    }
    byId('notesAddLink').onclick = event => openUrlForm(event.currentTarget, false);
    byId('notesAddVideo').onclick = event => openUrlForm(event.currentTarget, true);
    byId('notesCancelLink').onclick = () => { closeUrlForm(); restoreSelection(); };
    urlForm.onsubmit = event => {
        event.preventDefault();
        const video = mediaTrigger?.id === 'notesAddVideo';
        const url = noteUrl(urlInput.value, video);
        if (!url) { status.textContent = video ? 'Enter an HTTPS video URL.' : 'Enter an HTTP, HTTPS or mailto link.'; return; }
        closeUrlForm();
        if (video && /\.(mp4|webm|ogg)$/i.test(new URL(url).pathname)) {
            const player = document.createElement('video');
            player.controls = true;
            player.preload = 'none';
            player.src = url;
            command('insertHTML', player.outerHTML + '<p><br></p>');
        } else if (!video && selection && !selection.collapsed) {
            command('createLink', url);
        } else {
            const link = document.createElement('a');
            link.href = url;
            link.rel = 'noopener noreferrer';
            link.target = '_blank';
            const embed = video && noteVideoEmbed(url);
            if (embed) link.className = 'noteVideo';
            link.textContent = embed ? 'Play ' + embed.name + ' video' : video ? 'Watch video' : url;
            command('insertHTML', link.outerHTML);
        }
    };
    saveButton.onclick = () => save();
    retry.onclick = () => draft ? save() : load();
    reload.onclick = async () => {
        if (!draft || await decide('Replace this draft with the saved notes?', 'Load saved copy', reload)) await load();
    };
    html.onclick = () => {
        const title = document.createElement('title');
        title.textContent = titleInput.value || notebookName();
        const body = document.createElement('div');
        body.id = 'notes';
        if (titleInput.value) {
            const heading = document.createElement('h1');
            heading.textContent = titleInput.value;
            body.append(heading);
        }
        const {category, tags = []} = fields.metadata();
        if (category || tags.length) {
            const details = document.createElement('p');
            details.textContent = [category, ...tags.map(tag => '#' + tag)].filter(Boolean).join(' · ');
            body.append(details);
        }
        body.append(...sanitizeNote(editor.innerHTML).childNodes);
        downloadCopy(scope + '-notes.html', new Blob([
            '<!doctype html><html lang="en"><head><meta charset="utf-8">', title.outerHTML,
            '<style>body{font:16px/1.6 system-ui;margin:32px;color:#172033}#notes{overflow-wrap:anywhere}img,video{max-width:100%;height:auto}table{border-collapse:collapse}td,th{border:1px solid #aaa;padding:6px}.noteColumns{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}@media(max-width:520px){.noteColumns{grid-template-columns:1fr}}</style></head><body>', body.outerHTML, '</body></html>',
        ], {type:'text/html;charset=utf-8'}));
    };
    json.onclick = () => {
        const owner = scope === 'project' ? {project:projectName} : {scope:'account'};
        const notes = {version:2, ...owner, ...fields.metadata(), html:sanitizeNote(editor.innerHTML).innerHTML};
        if (titleInput.value) notes.title = titleInput.value;
        downloadCopy(scope + '-notes.json', new Blob([JSON.stringify(notes, null, 2) + '\n'], {type:'application/json'}));
    };
    importButton.onclick = () => importFile.click();
    importFile.onchange = async () => {
        const file = importFile.files[0];
        importFile.value = '';
        if (!file) return;
        const editing = draft;
        try {
            if (file.size > 4194304) throw new Error('Choose a notes JSON file smaller than 4 MiB.');
            const data = JSON.parse(await file.text());
            const markup = data?.version === 2 && typeof data.html === 'string' ? sanitizeNote(data.html).innerHTML
                : data?.version === 1 && typeof data.text === 'string' ? plainNote(data.text) : null;
            if (markup === null) throw new Error('Choose a fileMagician notes JSON export.');
            if (editing !== draft || editor.contentEditable !== 'true') return;
            const title = typeof data.title === 'string' ? data.title.slice(0, titleInput.maxLength) : '';
            const metadata = noteMetadata(data);
            writeNotebook(withDraft(title, storeNote(markup), metadata));
            if ((titleInput.value || Object.keys(fields.metadata()).length || editor.textContent.trim() || editor.querySelector('img,video,table')) &&
                !await decide('Replace this note with the import?', 'Import notes', importButton)) return;
            if (editing !== draft || editor.contentEditable !== 'true') return;
            closePreview();
            titleInput.value = title;
            fields.set(metadata);
            editor.innerHTML = markup;
            queueSave();
        } catch (error) {
            status.textContent = error.message;
        }
    };
    return toggle;
}
