import { byId, request } from '../../../Shared/Scripts/api.js';
import { decide, hidePanel, showPanel } from '../../../Shared/Scripts/panels.js';
import { routeUrl } from '../../../Shared/Scripts/routes.js';
import { downloadCopy } from '../../../Shared/Scripts/shared.js';
import { noteByteLimit, noteUrl, noteVideoEmbed, plainNote, readNote, sanitizeNote, storeNote } from './notes-format.js';

export function prepareNotes() {
    const panel = byId('notesPanel');
    if (!panel) return;
    const editor = byId('projectNotes');
    const status = byId('notesStatus');
    const retry = byId('notesRetry');
    const reload = byId('notesReload');
    const html = byId('notesHtml');
    const json = byId('notesJson');
    const format = byId('notesFormat');
    const importButton = byId('notesImport');
    const importFile = byId('notesImportFile');
    const trigger = byId('sidebarNotes');
    const scopePicker = byId('notesScope');
    const saveButton = byId('notesSave');
    const block = byId('notesBlock');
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
    let saved;
    let savedMarkup = '';
    let timer;
    let busy = false;
    let conflict = false;
    let selection;
    let mediaTrigger;

    function closePreview() {
        preview.hidden = true;
        playerFrame.removeAttribute('src');
    }

    function dirty() {
        return !!saved && editor.innerHTML !== savedMarkup;
    }

    function updateWarning() {
        panel.toggleAttribute('data-unsaved', busy && !!saved || dirty());
        saveButton.disabled = busy || conflict || !dirty();
        if (scopePicker) scopePicker.disabled = busy;
    }

    async function load(target = scope) {
        if (busy) return;
        busy = true;
        updateWarning();
        editor.contentEditable = 'false';
        format.inert = retry.disabled = reload.disabled = true;
        retry.hidden = true;
        status.textContent = 'Loading notes…';
        try {
            saved = await request(notesUrl(target));
            scope = target;
            closePreview();
            selection = undefined;
            editor.innerHTML = readNote(saved.text);
            savedMarkup = editor.innerHTML;
            conflict = false;
            reload.hidden = true;
            html.disabled = json.disabled = importButton.disabled = false;
            status.textContent = 'Saved privately';
        } catch (error) {
            status.textContent = error.message;
            retry.hidden = !!saved;
        } finally {
            if (scopePicker) scopePicker.value = scope;
            busy = retry.disabled = reload.disabled = false;
            editor.contentEditable = String(!!saved);
            format.inert = !saved;
            updateWarning();
        }
    }

    async function save() {
        clearTimeout(timer);
        if (busy || conflict) return;
        retry.hidden = true;
        if (!dirty()) {
            status.textContent = 'Saved privately';
            updateWarning();
            return;
        }
        busy = true;
        updateWarning();
        status.textContent = 'Saving…';
        try {
            const markup = editor.innerHTML;
            const text = storeNote(markup);
            if (new TextEncoder().encode(text).length > noteByteLimit) throw new Error('Notes exceed 2 MiB. Remove an image or download your draft.');
            saved = await request(notesUrl(scope), {text, revision:saved.revision});
            savedMarkup = markup;
            status.textContent = 'Saved privately';
            if (dirty()) queueSave();
        } catch (error) {
            conflict = error.status === 409;
            reload.hidden = !conflict;
            retry.hidden = conflict;
            status.textContent = error.message;
        } finally {
            busy = false;
            updateWarning();
        }
    }

    if (scopePicker) scopePicker.onchange = async () => {
        const target = scopePicker.value;
        scopePicker.value = scope;
        if (busy || target === scope) return;
        if (dirty() && !conflict) await save();
        if (dirty()) {
            if (!await decide('Switch notebooks and discard these unsaved edits?', 'Discard edits', scopePicker)) return;
        }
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
        if (!saved) load();
    };
    panel.addEventListener('closing', () => {
        trigger.setAttribute('aria-expanded', 'false');
        closeUrlForm();
        closePreview();
        if (dirty()) save();
    });
    editor.oninput = queueSave;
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
    closeVideo.onclick = () => { closePreview(); restoreSelection(); };
    editor.onkeydown = event => {
        if (event.key === 'Enter' && event.target !== editor) playVideo(event);
        else if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
            event.preventDefault();
            save();
        }
    };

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
        if (!panel.hasAttribute('open')) return;
        const active = getSelection();
        if (!active.rangeCount || !editor.contains(active.anchorNode) || !editor.contains(active.focusNode)) return;
        selection = active.getRangeAt(0).cloneRange();
        for (const button of formatButtons.filter(button => button.hasAttribute('aria-pressed'))) {
            button.setAttribute('aria-pressed', String(document.queryCommandState(button.dataset.command)));
        }
        const element = active.anchorNode.nodeType === Node.TEXT_NODE ? active.anchorNode.parentElement : active.anchorNode;
        const tag = element.closest('h2,h3,h4,blockquote,pre')?.localName;
        block.value = tag || 'p';
    });

    async function insertImage(file) {
        const notebook = scope;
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
            if (scope !== notebook || editor.contentEditable !== 'true') return;
            const image = document.createElement('img');
            image.src = canvas.toDataURL('image/webp', 0.8);
            image.alt = file.name === 'image.png' ? 'Pasted image' : file.name;
            if (new TextEncoder().encode(storeNote(editor.innerHTML) + image.outerHTML).length > noteByteLimit) {
                throw new Error('This image would exceed the 2 MiB notebook limit.');
            }
            command('insertHTML', image.outerHTML);
        } catch (error) {
            status.textContent = error.message;
        }
    }

    editor.onpaste = event => {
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
        button.onclick = () => command(button.dataset.command);
    }
    block.onchange = () => command('formatBlock', block.value);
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
        byId('notesInsertUrl').textContent = video ? 'Insert video' : 'Insert link';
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
    saveButton.onclick = save;
    retry.onclick = () => saved ? save() : load();
    reload.onclick = async () => {
        if (await decide('Replace this draft with the saved notes?', 'Load saved copy', reload)) await load();
    };
    html.onclick = () => {
        const title = document.createElement('title');
        title.textContent = notebookName();
        const body = document.createElement('div');
        body.id = 'notes';
        body.append(...sanitizeNote(editor.innerHTML).childNodes);
        downloadCopy(scope + '-notes.html', new Blob([
            '<!doctype html><html lang="en"><head><meta charset="utf-8">', title.outerHTML,
            '<style>body{font:16px/1.6 system-ui;margin:32px;color:#172033}#notes{overflow-wrap:anywhere}img,video{max-width:100%;height:auto}table{border-collapse:collapse}td,th{border:1px solid #aaa;padding:6px}.noteColumns{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}@media(max-width:520px){.noteColumns{grid-template-columns:1fr}}</style></head><body>', body.outerHTML, '</body></html>',
        ], {type:'text/html;charset=utf-8'}));
    };
    json.onclick = () => {
        const owner = scope === 'project' ? {project:projectName} : {scope:'account'};
        const notes = {version:2, ...owner, html:sanitizeNote(editor.innerHTML).innerHTML};
        downloadCopy(scope + '-notes.json', new Blob([JSON.stringify(notes, null, 2) + '\n'], {type:'application/json'}));
    };
    importButton.onclick = () => importFile.click();
    importFile.onchange = async () => {
        const file = importFile.files[0];
        importFile.value = '';
        if (!file) return;
        const notebook = scope;
        try {
            if (file.size > 4194304) throw new Error('Choose a notes JSON file smaller than 4 MiB.');
            const data = JSON.parse(await file.text());
            const markup = data?.version === 2 && typeof data.html === 'string' ? sanitizeNote(data.html).innerHTML
                : data?.version === 1 && typeof data.text === 'string' ? plainNote(data.text) : null;
            if (markup === null) throw new Error('Choose a fileMagician notes JSON export.');
            if (new TextEncoder().encode(storeNote(markup)).length > noteByteLimit) throw new Error('Imported notes exceed 2 MiB.');
            if (scope !== notebook || editor.contentEditable !== 'true') return;
            if ((editor.textContent.trim() || editor.querySelector('img,video,table')) &&
                !await decide('Replace the current notes with this import?', 'Import notes', importButton)) return;
            if (scope !== notebook || editor.contentEditable !== 'true') return;
            closePreview();
            editor.innerHTML = markup;
            queueSave();
        } catch (error) {
            status.textContent = error.message;
        }
    };
    return toggle;
}
