import { sessionFetch } from '../../../Shared/Scripts/session.js';
import { byId, fail } from '../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../Shared/Scripts/routes.js';
import { downloadCopy } from '../../../Shared/Scripts/shared.js';
import { openWorkflow, workflow } from '../../Editor/Scripts/saveReview.js';

export function startWorkspaceBackup() {
    const trigger = byId('workspaceBackup');
    async function submit(operation, body = new FormData()) {
        const response = await sessionFetch(routeUrl('files',{operation}),{method:'POST',body});
        if (response.redirected) throw new Error('Session expired. Sign in again.');
        if (!response.ok) {
            const data = await response.json().catch(() => ({}));
            throw new Error(data.error || 'The backup request failed.');
        }
        return response;
    }
    trigger.onclick = () => {
        const body = workflow('Backup & verify');
        const help = document.createElement('p');
        help.textContent = 'Download workspace files as a ZIP. The archive can contain sensitive files. Verification extracts the ZIP into a temporary private folder and removes the test copy afterward.';
        const download = document.createElement('button');
        download.type = 'button';
        download.textContent = 'Download workspace backup';
        const form = document.createElement('form');
        const label = document.createElement('label');
        label.textContent = 'ZIP to verify ';
        const file = document.createElement('input');
        file.type = 'file';
        file.accept = '.zip,application/zip';
        file.required = true;
        label.append(file);
        const verify = document.createElement('button');
        verify.type = 'submit';
        verify.textContent = 'Test restore';
        const output = document.createElement('output');
        output.setAttribute('aria-live','polite');
        form.append(label,verify);
        body.append(help,download,form,output);
        download.onclick = async () => {
            download.disabled = true;
            try {
                const response = await submit('download_backup');
                const name = /filename="([^"]+)"/.exec(response.headers.get('Content-Disposition') || '')?.[1] || 'filemagician-backup.zip';
                downloadCopy(name,await response.blob());
            } catch (error) { fail(error); }
            finally { download.disabled = false; }
        };
        form.onsubmit = async event => {
            event.preventDefault();
            const data = new FormData();
            data.append('backup',file.files[0]);
            verify.disabled = true;
            output.value = 'Testing restore…';
            try {
                const response = await submit('verify_backup',data);
                const result = await response.json();
                output.value = 'Test restore passed. Verified ' + result.files + ' files (' + result.bytes + ' bytes).';
            } catch (error) { output.value = ''; fail(error); }
            finally { verify.disabled = false; }
        };
        openWorkflow(trigger);
    };
}
