import { routeUrl } from './routes.js';
/**
 * Save generated files through the normal upload checks. The server resolves
 * name collisions, so exporting an edited copy cannot overwrite the source.
 */
import { csrf } from './api.js';
import { checkSession } from './session.js';
export { downloadCopy } from './download.js';

export async function saveCopy(directory, name, blob, scene) {
    const body = new FormData();
    body.append('directory', directory);
    body.append('files[]', blob, name);
    if (scene) body.append('imageScene', scene, 'scene.fm.json');
    const response = await fetch(routeUrl('uploads'), {method: 'POST', headers: {'X-CSRF-Token': csrf}, body});
    if (response.redirected || response.status === 403) void checkSession();
    if (response.redirected) throw new Error('Session expired. Sign in again to resume.');
    const result = await response.json();
    if (!response.ok || (!result.files?.length && !result.uploaded?.length)) throw new Error(result.error || 'Cannot save the generated file.');
    const staged = !!result.uploaded?.length;
    const file = staged ? result : result.files[0];
    const id = staged ? result.uploaded[0] : file.id;
    return {id, name:id.split('/').at(-1), staged, revision:file.revision, sceneSaved:file.sceneSaved};
}
