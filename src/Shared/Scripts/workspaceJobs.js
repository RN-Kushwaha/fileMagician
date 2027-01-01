import { request, notify } from './api.js';
import { routeUrl } from './routes.js';

const endpoint = operation => routeUrl('files', {operation});
const key = 'fm-job:' + endpoint('job_status');
const labels = {
    compress:'Create ZIP', extract:'Extract archive', backup:'Workspace backup', verify:'Test restore',
    stage_plan:'Plan staging copy', stage_create:'Create staging copy', stage_compare:'Compare changes'
};
const phases = {
    prepare:'Checking files', compress:'Compressing', extract:'Extracting privately', verify:'Verifying files',
    publish:'Checking destination', live:'Checking live files', draft:'Checking draft files',
    initialize:'Preparing folders', copy:'Copying files', validate:'Verifying both copies'
};
let running = false;
const active = job => ['queued', 'running'].includes(job.status);
const send = (operation, id) => request(endpoint(operation), {job:id});
const delay = ms => new Promise(resolve => setTimeout(resolve,ms));

function remember(id) {
    try {
        if (id) sessionStorage.setItem(key,id);
        else sessionStorage.removeItem(key);
    } catch { /* Private browsing may disable session storage. */ }
}

function progress(job) {
    const card = document.createElement('section');
    card.className = 'workspaceJob toast';
    card.dataset.tone = 'info';
    const title = document.createElement('strong');
    title.textContent = labels[job.kind];
    const details = document.createElement('output');
    details.setAttribute('aria-live','polite');
    const meter = document.createElement('progress');
    meter.setAttribute('aria-label',title.textContent);
    const cancel = document.createElement('button');
    cancel.type = 'button';
    cancel.textContent = 'Cancel';
    cancel.onclick = async () => {
        cancel.disabled = true;
        details.textContent = 'Cancelling…';
        try { await send('job_cancel', job.id); }
        catch (error) { cancel.disabled = false; notify(error.message,true); }
    };
    card.append(title,details,meter,cancel);
    document.body.append(card);
    return {
        update(state) {
            if (!cancel.disabled) {
                const count = state.total ? ' · ' + state.done + ' of ' + state.total : '';
                details.textContent = state.busy ? 'Waiting for workspace' : phases[state.phase] + count;
            }
            if (state.total) { meter.max = state.total; meter.value = state.done; }
            else meter.removeAttribute('value');
        },
        close() { card.remove(); }
    };
}

async function follow(job) {
    remember(job.id);
    const card = progress(job);
    let failures = 0;
    try {
        while (active(job)) {
            card.update(job);
            // A recent CLI heartbeat gives the scheduled worker priority. If it stops,
            // this tab takes over one bounded slice at a time.
            await delay(job.worker ? 1000 : job.busy ? 500 : 80);
            try {
                job = await send(job.worker ? 'job_status' : 'job_step', job.id);
                failures = 0;
            } catch (error) {
                if (error.status || ++failures > 3) throw error;
                await delay(failures * 500);
            }
        }
        remember(null);
        if (job.status !== 'completed') throw new Error(job.message || 'Operation stopped.');
        return job;
    } finally { card.close(); }
}

export async function startJob(kind, data = {}) {
    if (running) throw new Error('A workspace operation is already running.');
    running = true;
    try {
        let job;
        if (kind.startsWith('stage_')) {
            job = await request(routeUrl('releaseApi'), {...data, action:kind.slice(6), background:'1'});
        } else {
            if (data instanceof FormData) data.set('kind',kind);
            else data = {...data,kind};
            job = await request(endpoint('job_start'),data);
        }
        return await follow(job);
    } catch (error) {
        if (error.status === 409) {
            const current = await send('job_status','').catch(() => null);
            if (current && active(current)) {
                remember(current.id);
                throw new Error('A job is pending. Reload this page to resume or cancel it.');
            }
        }
        throw error;
    } finally { running = false; }
}

export async function resumeJob() {
    if (running) return;
    let id;
    try { id = sessionStorage.getItem(key); } catch { return; }
    if (!id) return;
    running = true;
    try {
        const job = await send('job_status',id);
        return await follow(job);
    } catch (error) {
        if (error.status === 404) remember(null);
        else throw error;
    } finally { running = false; }
}
