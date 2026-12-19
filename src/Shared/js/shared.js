import { routeUrl } from './routes.js';
/**
 * Save generated files through the normal upload checks. The server resolves
 * name collisions, so exporting an edited copy cannot overwrite the source.
 */
import { csrf } from './api.js';

export async function saveCopy(directory, name, blob) {
    const body = new FormData();
    body.append('directory', directory);
    body.append('files[]', blob, name);
    const response = await fetch(routeUrl('uploads'), {method: 'POST', headers: {'X-CSRF-Token': csrf}, body});
    if (response.redirected) throw new Error('Session expired. Sign in again.');
    const result = await response.json();
    if (!response.ok || !result.files?.length) throw new Error(result.error || 'Cannot save the generated file.');
    return result.files[0].name;
}

export function downloadCopy(name, blob) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = name;
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 60000);
}
