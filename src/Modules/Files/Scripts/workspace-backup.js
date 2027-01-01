import { startJob } from '../../../Shared/Scripts/workspaceJobs.js';
import { sessionFetch } from '../../../Shared/Scripts/session.js';
import { byId, fail } from '../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../Shared/Scripts/routes.js';
import { downloadCopy } from '../../../Shared/Scripts/shared.js';
import { openWorkflow, workflow } from '../../Editor/Scripts/saveReview.js';

export async function downloadBackup(id) {
    const response = await sessionFetch(routeUrl('files',{operation:'job_download'}), {
        method:'POST', body:new URLSearchParams({job:id})
    });
    if (response.redirected) throw new Error('Session expired. Sign in again.');
    if (!response.ok) {
        const data = await response.json().catch(() => ({}));
        throw new Error(data.error || 'The backup request failed.');
    }
    const name = /filename="([^"]+)"/.exec(response.headers.get('Content-Disposition') || '')?.[1] || 'filemagician-backup.zip';
    downloadCopy(name, await response.blob());
}

export function startWorkspaceBackup() {
    const trigger = byId('workspaceBackup');
    return () => {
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
                const job = await startJob('backup');
                await downloadBackup(job.id);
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
                const { result } = await startJob('verify',data);
                output.value = 'Test restore passed. Verified ' + result.files + ' files (' + result.bytes + ' bytes).';
            } catch (error) { output.value = ''; fail(error); }
            finally { verify.disabled = false; }
        };
        openWorkflow(trigger);
    };
}
