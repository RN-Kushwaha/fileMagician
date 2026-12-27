/**
 * Resize a canvas snapshot with its aspect ratio locked. Report the actual
 * encoded size before saving a separate JPEG, WebP or PNG copy.
 */
import { showPanel, hidePanel } from '../../../../Shared/Scripts/panels.js';
import { byId, notify } from '../../../../Shared/Scripts/api.js';
import { downloadCopy, saveCopy } from '../../../../Shared/Scripts/shared.js';

export function enableOptimization(id, originalSize, snapshot) {
    const dialog = byId('optimizer');
    const format = byId('exportFormat');
    const quality = byId('exportQuality');
    const width = byId('exportWidth');
    const status = byId('exportSize');
    const save = byId('exportCopy');
    const download = byId('exportDownload');
    let source, blob, name;
    let version = 0;
    function encode() {
        const request = ++version;
        save.disabled = download.disabled = true;
        quality.disabled = format.value === 'png';
        if (!width.checkValidity()) {
            status.textContent = 'Use a width between 1 and ' + source.width + ' px.';
            return;
        }
        const canvas = document.createElement('canvas');
        canvas.width = width.valueAsNumber;
        canvas.height = Math.max(1, Math.round(source.height * canvas.width / source.width));
        const ctx = canvas.getContext('2d');
        ctx.imageSmoothingQuality = 'high';
        if (format.value === 'jpeg') {
            ctx.fillStyle = 'white';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
        }
        ctx.drawImage(source, 0, 0, canvas.width, canvas.height);
        status.textContent = 'Encoding…';
        const mime = 'image/' + format.value;
        canvas.toBlob(result => {
            if (request !== version) return;
            if (!result || result.type !== mime) {
                status.textContent = 'This format is unavailable. Try PNG or JPEG.';
                return;
            }
            blob = result;
            name = id.split('/').pop().replace(/\.[^.]+$/, '') + '-optimized.' + format.value;
            const size = n => (n / 1024).toFixed(1) + ' KiB';
            status.textContent = canvas.width + ' × ' + canvas.height + ' · '
                + (originalSize === null ? '' : size(originalSize) + ' → ') + size(blob.size);
            save.disabled = download.disabled = false;
        }, mime, quality.valueAsNumber / 100);
    }
    const trigger = byId('optimize');
    trigger.onclick = () => {
        if (dialog.hasAttribute('open')) { hidePanel(dialog); return; }
        source = snapshot();
        width.value = width.max = source.width;
        showPanel(dialog, trigger);
        width.focus();
        encode();
    };
    dialog.querySelector('form').onsubmit = event => event.preventDefault();
    dialog.addEventListener('close', () => { version++; source = blob = null; });
    dialog.oninput = encode;
    download.onclick = () => downloadCopy(name, blob);
    save.onclick = async () => {
        save.disabled = true;
        try {
            const saved = await saveCopy(id.includes('/') ? id.slice(0, id.lastIndexOf('/')) : '/', name, blob);
            hidePanel(dialog);
            notify(saved.staged ? 'Staged ' + saved.name + ' in the Publish queue.' : 'Saved ' + saved.name);
        } catch (error) { status.textContent = error.message; save.disabled = false; }
    };
}
