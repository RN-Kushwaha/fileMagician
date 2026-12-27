/**
 * Preview files locally. Edits happen in a modal draft and can only produce a
 * new copy. Preserve the original download link even if parsing fails.
 */
import { showPanel, hidePanel, decide } from '../../../Shared/Scripts/panels.js';
import { byId, notify } from '../../../Shared/Scripts/api.js';
import { saveCopy, downloadCopy } from '../../../Shared/Scripts/shared.js';
import { showSkeleton } from '../../../Shared/Scripts/loading.js';
import { refreshTree } from '../../Files/Scripts/tree.ts';
import { grid } from './grid.js';
import { assetUrl } from '../../../Shared/Scripts/routes.js';

function processOffice(data) {
    return new Promise((resolve, reject) => {
        const worker = new Worker(assetUrl('js/office-worker.js'), {type:'module'});
        const finish = result => {
            clearTimeout(timeout);
            worker.terminate();
            if (result.error) reject(new Error(result.error));
            else resolve(result);
        };
        const timeout = setTimeout(() => finish({error:'Document processing timed out.'}), 12000);
        worker.onerror = () => finish({error:'The Office viewer could not start.'});
        worker.onmessage = event => finish(event.data);
        worker.postMessage(data, data.buffer ? [data.buffer] : []);
    });
}

function paragraphs(xml) {
    if (/<!DOCTYPE|<!ENTITY/i.test(xml)) throw new Error('Unsupported document markup.');
    const doc = new DOMParser().parseFromString(xml, 'application/xml');
    if (doc.documentElement.localName !== 'document') throw new Error('Invalid Word document.');
    const lines = [];
    for (const node of doc.getElementsByTagNameNS('*', '*')) {
        if (node.localName === 'p') lines.push('');
        if (!lines.length) continue;
        if (node.localName === 't') lines[lines.length - 1] += node.textContent;
        if (node.localName === 'tab') lines[lines.length - 1] += '\t';
        if (node.localName === 'br') lines[lines.length - 1] += '\n';
    }
    return lines.join('\n');
}

function element(tag, text, parent) {
    const node = document.createElement(tag);
    node.textContent = text;
    parent.append(node);
    return node;
}

function display(parent, data, changed) {
    if (!data.sheets) {
        const text = element(changed ? 'textarea' : 'article', data.text, parent);
        text.className = 'wordPaper';
        text.setAttribute('aria-label', 'Document text');
        if (changed) text.oninput = () => { data.text = text.value; changed(); };
        return;
    }
    const selector = element('select', '', parent);
    selector.setAttribute('aria-label', 'Worksheet');
    for (const sheet of data.sheets) selector.add(new Option(sheet.name));
    const sheet = element('div', '', parent);
    sheet.className = 'sheet';
    selector.onchange = () => grid(sheet, data.sheets[selector.selectedIndex].rows, changed);
    selector.onchange();
}

function editCopy(source, id, directory) {
    if (document.querySelector('.officeDraft')) return;
    const data = structuredClone(source);
    const ext = data.sheets ? 'xlsx' : 'docx';
    const name = id.split('/').pop().replace(/\.[^.]+$/, '') + '-edited.' + ext;
    const dialog = element('section', '', document.body);
    dialog.className = 'officeDraft drawer';
    dialog.hidden = true;
    const bar = element('header', '', dialog);
    element('h2', 'Edit a copy', bar);
    const download = element('button', 'Download', bar);
    const save = element('button', 'Save copy', bar);
    save.className = 'primary';
    const close = element('button', 'Close', bar);
    const status = element('p', '', dialog);
    status.textContent = data.sheets ? 'Exports displayed values from all sheets as text. Formulas and styling are omitted.'
        : 'Exports plain paragraphs to DOCX. Images, layout and styling are omitted.';
    display(dialog, data, () => dialog.classList.add('dirty'));
    dialog.onclose = () => dialog.remove();
    dialog.oncancel = event => { event.preventDefault(); close.click(); };
    close.onclick = async () => {
        if (!dialog.classList.contains('dirty') || await decide('Discard changes to this copy?', 'Discard', close)) hidePanel(dialog);
    };
    async function publish(local) {
        dialog.inert = true;
        try {
            const {bytes} = await processOffice(data);
            const blob = new Blob([bytes]);
            if (local) {
                downloadCopy(name, blob);
                dialog.classList.remove('dirty');
            } else {
                const saved = await saveCopy(directory, name, blob);
                dialog.classList.remove('dirty');
                hidePanel(dialog);
                refreshTree();
                notify(saved.staged ? 'Staged ' + saved.name + ' in the Publish queue.' : 'Saved ' + saved.name);
            }
        } catch (error) { status.textContent = error.message; }
        finally { if (dialog.hasAttribute('open')) dialog.inert = false; }
    }
    save.onclick = () => publish(false);
    download.onclick = () => publish(true);
    showPanel(dialog);
}

export async function openOffice(parent, id, directory, size, url) {
    const panel = element('div', '', parent);
    panel.className = 'office';
    const status = element('p', '', panel);
    const limit = 8 * 1024 * 1024;
    if (size > limit) { status.textContent = 'Office previews are limited to 8 MiB.'; return; }
    const loading = element('div', '', panel);
    const finish = showSkeleton(loading, 'Opening document');
    try {
        const response = await fetch(url);
        if (!response.ok || response.redirected || Number(response.headers.get('content-length')) > limit) {
            throw new Error('Document unavailable. Check your session and the file size.');
        }
        const buffer = await response.arrayBuffer();
        if (!panel.isConnected) return;
        if (buffer.byteLength > limit) throw new Error('Office previews are limited to 8 MiB.');
        const data = await processOffice({buffer, type:id.split('.').pop().toLowerCase()});
        if (!panel.isConnected) return;
        if (data.xml) { data.text = paragraphs(data.xml); delete data.xml; }
        status.textContent = data.sheets ? 'Spreadsheet · displayed values' : 'Document · text preview';
        const edit = element('button', 'Edit a copy', status);
        edit.className = 'primary';
        edit.onclick = () => editCopy(data, id, directory);
        display(panel, data);
        if (data.sheets && panel.isConnected && !parent.hidden) {
            byId('line').textContent = data.sheets.length + (data.sheets.length === 1 ? ' sheet' : ' sheets');
            byId('line').title = 'Number of sheets: ' + data.sheets.length;
        }
    } catch (error) { status.textContent = error.message; }
    finally {
        finish();
        loading.remove();
    }
}
