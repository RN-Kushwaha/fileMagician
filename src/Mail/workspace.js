import { byId, request } from '../Shared/js/api.js';
import { routeUrl } from '../Shared/js/routes.js';
import { confirmRemoval } from '../Shared/js/panels.js';
import { startProfile } from '../Auth/profile.js';
import { startSettingsDrawer } from '../Shared/js/systemView.js';
import { startProjectNotes } from '../Storage/project-notes.js';
import { inspectMessage } from './inspection.js';

const site = byId('mailSite');
const selector = byId('mailConnections');
const connection = byId('mailConnection');
const settings = byId('mailDefaults');
const test = byId('mailTest');
const replay = byId('mailReplay');
const body = byId('mailBody');
const status = byId('mailStatus');
let activeFolder = '';
let selection = '';
let selectedMessage = '';
let result;
let busy = false;

const values = form => Object.fromEntries(new FormData(form));
const field = (form,key) => form.elements.namedItem(key);
const mailUrl = params => routeUrl('formInbox',{folder:activeFolder,view:'mail',...params});
const nameOf = mode => ({disabled:'Disabled',capture:'Capture',mail:'PHP mail()',smtp:'SMTP'})[mode] || 'Disabled';

function modeOf(saved) {
    if (saved?.mode === 'disabled') return 'disabled';
    return result.environment === 'local' ? 'capture' : saved?.mode || 'disabled';
}

function replaceOptions(select,entries,empty,selected = select.value) {
    select.replaceChildren(new Option(empty,''),...entries.map(([id,saved]) => new Option(saved.name + ' · ' + id,id)));
    select.value = entries.some(([id]) => id === selected) ? selected : '';
}

function edit(id) {
    selection = id;
    selector.value = id;
    connection.reset();
    const saved = result.connections[id];
    const inherited = result.inherited.includes(id);
    byId('mailSaveConnection').disabled = inherited;
    for (const [key,value] of Object.entries(saved || {})) {
        if (key !== 'fallback' && field(connection,key)) field(connection,key).value = value;
    }
    field(connection,'reference').value = id;
    field(connection,'reference').readOnly = !!id;
    field(connection,'username').placeholder = saved?.hasUsername ? 'Leave blank to keep saved username' : '';
    field(connection,'password').placeholder = saved?.hasPassword ? 'Leave blank to keep saved password' : '';
    byId('mailRemoveConnection').hidden = !id || inherited;
    byId('mailSmtp').hidden = field(connection,'mode').value !== 'smtp';
    replaceOptions(field(connection,'fallback'),Object.entries(result.connections).filter(([ref,sender]) =>
        ref !== id && ['smtp','mail'].includes(sender.mode)),'No fallback',saved?.fallback || '');
}

function senderNotice() {
    const id = field(test,'reference').value || result[result.environment];
    const saved = result.connections[id];
    byId('mailSender').textContent = nameOf(modeOf(saved)) + (saved ? ' · From ' + saved.from : ' · Site default');
    field(test,'simulation').disabled = modeOf(saved) !== 'capture';
    field(test,'confirmLive').required = ['smtp','mail'].includes(modeOf(saved));
}

function button(label,handler) {
    const node = document.createElement('button');
    node.type = 'button';
    node.textContent = label;
    node.onclick = handler;
    return node;
}

function row(job) {
    const item = document.createElement('li');
    const details = document.createElement('details');
    const summary = document.createElement('summary');
    summary.textContent = job.state + ' · ' + job.subject + ' · ' + job.to;
    const note = document.createElement('p');
    note.textContent = job.detail + (job.state === 'retry' ? ' Next due ' + new Date(job.next * 1000).toLocaleString() + '.' : '');
    details.append(summary,note);
    if (job.submission) {
        const reference = document.createElement('p');
        reference.textContent = 'Submission ' + job.submission;
        details.append(reference);
    }
    const history = document.createElement('ol');
    for (const attempt of job.history) {
        const entry = document.createElement('li');
        entry.textContent = new Date(attempt.at * 1000).toLocaleString() + ' · ' + attempt.state + ' · ' + attempt.detail;
        history.append(entry);
    }
    if (history.childElementCount) details.append(history);
    if (result.writable && ['queued','retry'].includes(job.state)) {
        details.append(button('Cancel job',() => load({action:'cancel',id:job.id})));
    }
    if (result.writable && ['failed','retry','disabled'].includes(job.state)) {
        details.append(button('Retry job',() => load({action:'retry',id:job.id})));
    }
    item.append(details);
    return item;
}

function jobs() {
    const query = byId('mailFilter').value.trim().toLowerCase();
    const queue = byId('mailJobs');
    const captured = byId('mailCaptured');
    queue.replaceChildren(...result.jobs.filter(job => job.submission.includes(query)).map(row));
    captured.replaceChildren();
    for (const job of result.jobs.filter(job => job.state === 'captured')) {
        const item = document.createElement('li');
        item.append(button(job.subject + ' · ' + job.to, () => openMessage(job.id)));
        captured.append(item);
    }
    for (const [list,text] of [[queue,'No matching mail jobs.'],[captured,'No captured messages.']]) {
        if (list.childElementCount) continue;
        const empty = document.createElement('li');
        empty.textContent = text;
        list.append(empty);
    }
}

function render() {
    const entries = Object.entries(result.connections);
    replaceOptions(selector,entries,'New connection',selection);
    edit(selector.value);
    for (const environment of ['local','hosted']) {
        replaceOptions(field(settings,environment),entries,result.usesProject ? 'Project default' : 'Built-in default',result.siteDefaults[environment]);
    }
    byId('mailInherit').hidden = !result.canInherit;
    field(settings,'inheritProject').checked = result.usesProject;
    for (const key of ['captureTo','retention','execution']) field(settings,key).value = result[key] ?? 30;
    replaceOptions(field(test,'reference'),entries,'Site default');
    replaceOptions(field(replay,'reference'),entries.filter(([,saved]) => ['smtp','mail'].includes(modeOf(saved))),'Choose live connection');
    senderNotice();
    byId('mailMode').textContent = result.environment === 'local' ? 'Capture environment' : 'Hosted · ' + nameOf(modeOf(result.connections[result.hosted]));
    byId('mailAvailability').textContent = (result.smtpAvailable ? 'TLS sockets available.' : 'SMTP requires OpenSSL and outbound network access.')
        + (result.mailAvailable ? ' PHP mail is available.' : ' PHP mail is unavailable.');
    byId('mailLastRun').textContent = (field(settings,'execution').selectedOptions[0]?.textContent || '') + ' · ' +
        (result.lastRun ? 'Last run ' + result.lastRun.method + ' at ' + new Date(result.lastRun.at * 1000).toLocaleString() : 'No runs yet');
    const writable = result.writable;
    for (const form of [connection,settings,test,replay]) form.inert = !writable;
    for (const id of ['mailClear','mailClearHistory','mailProcess']) byId(id).disabled = !writable;
    if (!result.jobs.some(job => job.id === selectedMessage && job.state === 'captured')) {
        selectedMessage = '';
        byId('mailPreview').hidden = true;
    }
    replay.hidden = !writable || field(replay,'reference').options.length < 2;
    jobs();
}

async function openMessage(id) {
    const folder = activeFolder;
    try {
        const {message} = await request(mailUrl({message:id}));
        if (folder !== activeFolder || result?.jobs.every(job => job.id !== id)) return;
        selectedMessage = id;
        inspectMessage(message);
        byId('mailPreview').hidden = false;
        field(replay,'to').value = message.to;
        field(replay,'confirmLive').checked = false;
    } catch (error) {
        status.textContent = error.message;
    }
}

async function load(data) {
    if (busy) return;
    busy = site.inert = body.inert = true;
    status.textContent = 'Loading mail…';
    try {
        const firstView = body.hidden;
        result = await request(mailUrl(),data);
        body.hidden = false;
        render();
        if (firstView && location.hash === '#mailCatcher') byId('mailCatcher').scrollIntoView();
        status.textContent = result.notice || (result.writable ? '' : 'This project is read-only.');
    } catch (error) {
        status.textContent = error.message;
    } finally {
        busy = site.inert = body.inert = false;
    }
}

site.onsubmit = event => {
    event.preventDefault();
    const folder = field(site,'folder').value.trim();
    if (activeFolder !== folder) {
        activeFolder = folder;
        body.hidden = true;
        selectedMessage = selection = '';
        if (result) byId('mailFilter').value = '';
        history.replaceState(null,'',routeUrl('mail',{folder}) + location.hash);
    }
    void load();
};
selector.onchange = () => edit(selector.value);
field(connection,'mode').onchange = () => { byId('mailSmtp').hidden = field(connection,'mode').value !== 'smtp'; };
field(test,'reference').onchange = senderNotice;
byId('mailPreset').onchange = event => {
    const presets = {
        Brevo:['smtp-relay.brevo.com',587,'starttls',''],
        Postmark:['smtp.postmarkapp.com',587,'starttls',''],
        'Amazon SES':['email-smtp.us-east-1.amazonaws.com',587,'starttls',''],
        SendGrid:['smtp.sendgrid.net',587,'starttls','apikey'],
        Resend:['smtp.resend.com',465,'smtps','resend'],
    };
    if (!presets[event.target.value]) return;
    for (const [index,key] of ['host','port','tls','username'].entries()) {
        field(connection,key).value = presets[event.target.value][index];
    }
};
connection.onsubmit = event => {
    event.preventDefault();
    const data = values(connection);
    selection = data.reference;
    void load({action:'saveConnection',...data});
};
settings.onsubmit = event => {
    event.preventDefault();
    void load({action:'saveDefaults',...values(settings)});
};
test.onsubmit = async event => {
    event.preventDefault();
    const {attachmentFile,...data} = values(test);
    if (attachmentFile.size > 65536) {
        status.textContent = 'Choose a test attachment up to 64 KiB.';
        return;
    }
    if (attachmentFile.size) {
        data.attachmentName = attachmentFile.name;
        data.attachmentBytes = btoa(Array.from(new Uint8Array(await attachmentFile.arrayBuffer()),byte => String.fromCharCode(byte)).join(''));
    }
    field(test,'confirmLive').checked = false;
    void load({action:'test',...data});
};
replay.onsubmit = event => {
    event.preventDefault();
    const data = values(replay);
    field(replay,'confirmLive').checked = false;
    void load({action:'replay',id:selectedMessage,...data});
};
byId('mailDiagnose').onclick = () => load({action:'diagnose',reference:field(test,'reference').value || result[result.environment]});
byId('mailProcess').onclick = () => load({action:'process'});
byId('mailRefresh').onclick = () => load();
byId('mailFilter').oninput = jobs;
byId('mailClear').onclick = async event => {
    if (await confirmRemoval('Clear captured messages',event.currentTarget)) await load({action:'clear'});
};
byId('mailClearHistory').onclick = async event => {
    if (await confirmRemoval('Clear finished mail history',event.currentTarget)) await load({action:'clearHistory'});
};
byId('mailRemoveConnection').onclick = async event => {
    const reference = selection;
    if (await confirmRemoval('Remove connection',event.currentTarget)) {
        selection = '';
        await load({action:'removeConnection',reference});
    }
};

startProfile();
startSettingsDrawer();
startProjectNotes();
site.requestSubmit();
