/**
 * Resize a canvas snapshot with its aspect ratio locked. Report the actual
 * encoded size before saving a separate JPEG, WebP or PNG copy.
 */
import { showPanel, hidePanel } from '../../../../Shared/Scripts/panels.js';
import { byId, notify } from '../../../../Shared/Scripts/api.js';
import { downloadCopy, saveCopy } from '../../../../Shared/Scripts/shared.js';

const cleanups = new WeakMap();

export function enableOptimization(id, originalSize, snapshot) {
    const dialog = byId('optimizer');
    const format = byId('exportFormat');
    const quality = byId('exportQuality');
    const width = byId('exportWidth');
    const status = byId('exportSize');
    const save = byId('exportCopy');
    const download = byId('exportDownload');
    cleanups.get(dialog)?.();
    let source, blob, name, frame, encoding = false, version = 0;
    // Keep one source and at most one encode in flight during slider drags.
    function schedule() {
        version++;
        blob = null;
        save.disabled = download.disabled = true;
        quality.disabled = format.value === 'png';
        if (!encoding && !frame) frame = requestAnimationFrame(encode);
    }
    function encode() {
        frame = 0;
        if (!source) return;
        const request = version;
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
        const dimensions = canvas.width + ' × ' + canvas.height;
        encoding = true;
        canvas.toBlob(result => {
            encoding = false;
            if (request !== version) {
                if (source) schedule();
                return;
            }
            if (!result || result.type !== mime) {
                status.textContent = 'This format is unavailable. Try PNG or JPEG.';
                return;
            }
            blob = result;
            name = id.split('/').pop().replace(/\.[^.]+$/, '') + '-optimized.' + format.value;
            const size = n => (n / 1024).toFixed(1) + ' KiB';
            status.textContent = dimensions + ' · '
                + (originalSize === null ? '' : size(originalSize) + ' → ') + size(blob.size);
            save.disabled = download.disabled = false;
        }, mime, quality.valueAsNumber / 100);
        // toBlob takes a snapshot before returning.
        canvas.width = canvas.height = 0;
    }
    const trigger = byId('optimize');
    trigger.onclick = () => {
        if (dialog.hasAttribute('open')) { hidePanel(dialog); return; }
        source = snapshot();
        width.value = width.max = source.width;
        showPanel(dialog, trigger);
        width.focus();
        schedule();
    };
    dialog.querySelector('form').onsubmit = event => event.preventDefault();
    function release() {
        version++;
        cancelAnimationFrame(frame);
        frame = 0;
        if (source) source.width = source.height = 0;
        source = blob = null;
    }
    dialog.addEventListener('closing', release);
    cleanups.set(dialog, () => {
        if (dialog.hasAttribute('open')) hidePanel(dialog);
        dialog.removeEventListener('closing', release);
        release();
    });
    dialog.oninput = schedule;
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
