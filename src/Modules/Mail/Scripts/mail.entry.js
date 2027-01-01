import { dateTimeLabel } from '../../../Shared/Scripts/datetime.js';
import { localTable, tableRow, tableLink } from '../../../Shared/Scripts/listTable.js';
import { Inbox, Search, SquarePen, Tags, Users, Plug, Upload, X, Download, Play, Send, Trash2, ArrowLeft, ArrowRight, Reply, Forward, Plus, Save, CopyPlus,
    Layers, SlidersHorizontal, FlaskConical, Monitor, Smartphone, FileText, Code, Braces, RotateCcw, FileCode, Mail, Palette, ClipboardPlus, Clock, Paperclip, PenLine, ChevronDown } from 'lucide';
import { byId, request } from '../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../Shared/Scripts/routes.js';
import { confirmRemoval } from '../../../Shared/Scripts/panels.js';
import { startSystemPage } from '../../../Shared/Scripts/systemPage.js';
import { emptyList, listEditor, statusBadge } from './listEditor.js';
import { startMailNavigation } from './navigation.js';
import { inspectMessage } from './inbox/inspection.js';
import { mountMailboxes } from './inbox/mailboxes.js';
import { mountThreads } from './inbox/threads.js';
import { mountCampaigns } from './campaigns/campaigns.js';
import { mountAudience } from './campaigns/audience.js';
import { mountEmailDesigner } from './templates/designer.js';

const threads = mountThreads();
const mailboxes = mountMailboxes(threads);
const initialized = new Set();
const designer = mountEmailDesigner(() => initialized.delete('campaigns'));
const tools = new Map([
    ['templates', designer.init], ['campaigns', mountCampaigns()],
    ['subscribers', mountAudience()], ['mailboxes', mailboxes],
    ['conversations', (path,settings) => {
        threads.init(path,settings);
        if (settings.writable) void mailboxes(path);
    }],
]);

const site = byId('mailSite');
const connection = byId('mailConnection');
const settings = byId('mailDefaults');
const test = byId('mailTest');
const replay = byId('mailReplay');
const body = byId('mailBody');
const status = byId('mailStatus');
const activeFolder = site.elements.namedItem('folder').value.trim();
let selection = '';
let selectedMessage = '';
let result;
let busy = false;

const values = form => Object.fromEntries(new FormData(form));
const field = (form,key) => form.elements.namedItem(key);
const mailUrl = params => routeUrl('formInbox',{folder:activeFolder,view:'mail',...params});
const nameOf = mode => ({disabled:'Disabled',capture:'Capture',mail:'PHP mail()',smtp:'SMTP',brevo:'Brevo API',postmark:'Postmark API'})[mode] || 'Disabled';

const liveMode = mode => ['smtp','mail','brevo','postmark'].includes(mode);
function syncConnectionFields() {
    const mode = field(connection,'mode').value;
    const smtp = byId('mailSmtp');
    smtp.disabled = smtp.hidden = mode !== 'smtp';
    field(connection,'apiToken').disabled = byId('mailProviderToken').hidden = !['brevo','postmark'].includes(mode);
}

function modeOf(saved) {
    if (saved?.mode === 'disabled') return 'disabled';
    return result.environment === 'local' ? 'capture' : saved?.mode || 'disabled';
}

function replaceOptions(select,entries,empty,selected = select.value) {
    select.replaceChildren(new Option(empty,''),...entries.map(([id,saved]) => new Option(saved.name + ' · ' + id,id)));
    select.value = entries.some(([id]) => id === selected) ? selected : '';
}

const connections = byId('mailConnections');
const emptyConnections = emptyList(Plug,'No sending connections','Add a sender for replies, notifications and campaigns. You can also capture messages locally.');
const connectionEditor = listEditor(connections,byId('connectionEditor'),byId('mailNew'),emptyConnections,() => edit(''));
const showConnections = localTable({host:connections,label:'Connections',filter:['method','methods'],
    columns:[['Name','name',170,110],['Reference','id',150,110],['Delivery method','method',155],['From','from',210,130]],
    empty:emptyConnections,render:item => tableRow(
        tableLink(item.name,() => selectConnection(item.id)),item.id,item.method,item.from)});

function selectConnection(id) {
    edit(id);
    connectionEditor.open();
}

function edit(id) {
    selection = id;
    connectionEditor.allow(result.writable);
    connection.querySelector('h3 span').textContent = id ? 'Connection · ' + id : 'New connection';
    connection.reset();
    connection.querySelector('details').open = false;
    const saved = result.connections[id];
    const inherited = result.inherited.includes(id);
    byId('mailSaveConnection').disabled = inherited || !result.writable;
    for (const [key,value] of Object.entries(saved || {})) {
        if (key !== 'fallback' && field(connection,key)) field(connection,key).value = value;
    }
    field(connection,'reference').value = id;
    field(connection,'reference').readOnly = !!id;
    field(connection,'username').placeholder = saved?.hasUsername ? 'Leave blank to keep saved username' : '';
    field(connection,'password').placeholder = saved?.hasPassword ? 'Leave blank to keep saved password' : '';
    byId('mailRemoveConnection').hidden = !id || inherited || !result.writable;
    field(connection,'apiToken').placeholder = saved?.hasApiToken ? 'Leave blank to keep saved token' : '';
    syncConnectionFields();
    replaceOptions(field(connection,'fallback'),Object.entries(result.connections).filter(([ref,sender]) =>
        ref !== id && liveMode(sender.mode)),'No fallback',saved?.fallback || '');
}

function senderNotice() {
    const id = field(test,'reference').value || result[result.environment];
    const saved = result.connections[id];
    const mode = id && !saved ? 'disabled' : modeOf(saved);
    const live = liveMode(mode);
    byId('mailDiagnose').hidden = !saved || !result.writable;
    byId('mailSender').textContent = (saved ? saved.from + ' · ' : '') + (live
        ? 'This connection sends real email via ' + nameOf(mode) + '.'
        : mode === 'capture' ? 'Tests stay in Mail Catcher. No email will be sent.' : 'Choose an enabled connection or set one up in Connections.');
    field(test,'simulation').disabled = mode !== 'capture';
    field(test,'simulation').closest('label').hidden = mode !== 'capture';
    const confirm = field(test,'confirmLive');
    confirm.checked = false;
    confirm.required = live;
    confirm.closest('label').hidden = !live;
    const send = byId('mailSendTest');
    send.title = mode === 'capture' ? 'Capture test message' : 'Send test email';
    send.setAttribute('aria-label',send.title);
    send.disabled = mode === 'disabled' || !result.writable;
}

function button(label,handler) {
    const node = document.createElement('button');
    node.type = 'button';
    node.textContent = label;
    node.onclick = handler;
    return node;
}

const subject = ['Subject','subject',200,120];
const recipient = ['Recipient','to',210,130];
const created = ['Created','created',185,115];
const jobList = byId('mailJobs');
const queue = localTable({host:jobList,label:'Delivery history',filter:['state','statuses'],
    columns:[subject,recipient,['Status','state',110,90],created,['Submission','submission',160,110]],
    sort:'created',direction:'desc',empty:emptyList(RotateCcw,'No deliveries yet','Queued, captured and sent messages will appear here.'),render:job => tableRow(
        tableLink(job.subject || 'No subject',() => showJob(job)),job.to,statusBadge(job.state),dateTimeLabel(document.createElement('time'),job.created),job.submission || '—')});
const query = jobList.querySelector('input');
query.id = 'mailFilter';
query.value = jobList.dataset.submission;
query.placeholder = 'Search subject, recipient or submission';
const captured = localTable({host:byId('mailCaptured'),label:'Captured messages',filter:['to','recipients'],
    columns:[subject,recipient,created],sort:'created',direction:'desc',empty:emptyList(Inbox,'No captured messages','Run a transport test in capture mode to inspect an email here.'),render:job => {
        const open = tableLink(job.subject || 'No subject',() => openMessage(job.id));
        open.setAttribute('aria-label',job.subject + ' · ' + job.to);
        return tableRow(open,job.to,dateTimeLabel(document.createElement('time'),job.created));
    }});

function showJob(job) {
    const details = byId('jobDetails');
    const summary = document.createElement('h2');
    summary.id = 'jobTitle';
    summary.textContent = job.state + ' · ' + job.subject + ' · ' + job.to;
    const note = document.createElement('p');
    note.textContent = job.detail + (job.state === 'retry' ? ' Next due ' + new Date(job.next * 1000).toLocaleString() + '.' : '');
    details.replaceChildren(summary,note);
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
        details.append(button('Cancel job',() => { details.close(); void load({action:'cancel',id:job.id}); }));
    }
    if (result.writable && ['failed','retry','disabled'].includes(job.state)) {
        details.append(button('Retry job',() => { details.close(); void load({action:'retry',id:job.id}); }));
    }
    details.append(button('Close',() => details.close()));
    details.showModal();
}

function jobs() {
    queue(result.jobs);
    captured(result.jobs.filter(job => job.state === 'captured'));
}

function renderDefaults(entries) {
    for (const environment of ['local','hosted']) {
        replaceOptions(field(settings,environment),entries,result.usesProject ? 'Project default' : 'Built-in default',result.siteDefaults[environment]);
    }
    byId('mailInherit').hidden = !result.canInherit;
    field(settings,'trashDays').value = result.trashDays ?? 0;
    field(settings,'inheritProject').checked = result.usesProject;
    field(settings,'webhook').value = '';
    field(settings,'brevoSecret').value = '';
    field(settings,'postmarkSecret').value = '';
    field(settings,'brevoSecret').placeholder = result.hasBrevoSecret ? 'Leave blank to keep current password' : 'Disabled unless configured';
    field(settings,'clearBrevoSecret').checked = false;
    field(settings,'postmarkSecret').placeholder = result.hasPostmarkSecret ? 'Leave blank to keep current password' : 'Disabled unless configured';
    field(settings,'clearPostmarkSecret').checked = false;
    field(settings,'webhook').placeholder = result.hasWebhook ? 'Leave blank to keep current URL' : 'Disabled unless configured';
    field(settings,'clearWebhook').checked = false;
    field(settings,'publicUrl').value = result.publicUrl ?? '';
    field(settings,'formActions').value = result.formActions ?? 'disabled';
    for (const key of ['captureTo','retention','execution']) field(settings,key).value = result[key] ?? 30;
}

function render(refreshSettings) {
    const entries = Object.entries(result.connections);
    if (refreshSettings) {
        showConnections(entries.map(([id,item]) => ({id,name:item.name,from:item.from,method:nameOf(item.mode)})));
        edit(Object.hasOwn(result.connections,selection) ? selection : '');
        renderDefaults(entries);
    }
    replaceOptions(field(test,'reference'),entries,'Site default');
    replaceOptions(field(replay,'reference'),entries.filter(([,saved]) => liveMode(modeOf(saved))),'Choose live connection');
    senderNotice();
    byId('mailMode').textContent = result.environment === 'local' ? 'Capture environment' : 'Hosted · ' + nameOf(modeOf(result.connections[result.hosted]));
    byId('mailAvailability').textContent = (result.smtpAvailable ? 'TLS sockets available.' : 'SMTP requires OpenSSL and outbound network access.')
        + (result.mailAvailable ? ' PHP mail is available.' : ' PHP mail is unavailable.')
        + (result.apiAvailable ? ' Provider APIs are available.' : ' Provider APIs require PHP cURL.');
    const execution = [...field(settings,'execution').options].find(option => option.value === result.execution);
    byId('mailLastRun').textContent = (execution?.textContent || '') + ' · ' +
        (result.lastRun ? 'Last run ' + result.lastRun.method + ' at ' + new Date(result.lastRun.at * 1000).toLocaleString() : 'No runs yet');
    if (['cron','worker'].includes(result.execution)) {
        const run = result.scheduler;
        const recent = run?.method === result.execution && Date.now() - run.at * 1000 <= 3600000;
        byId('mailLastRun').textContent += recent
            ? ' · Scheduler last ran in ' + (run.live ? 'live' : 'capture') + ' mode at ' + new Date(run.at * 1000).toLocaleString()
            : ' · No matching scheduler run in the last hour. Scheduling is unavailable.';
    }
    const writable = result.writable;
    byId('mailCreate').hidden = !writable;
    for (const form of [connection,settings,test,replay]) form.inert = !writable;
    for (const id of ['mailClear','mailClearHistory','mailProcess','mailSaveDefaults']) byId(id).disabled = !writable;
    if (!result.jobs.some(job => job.id === selectedMessage && job.state === 'captured')) {
        selectedMessage = '';
        byId('mailPreview').hidden = true;
    }
    showReplay(result.jobs.find(job => job.id === selectedMessage));
    jobs();
    const sender = result.connections[result[result.environment]];
    byId('mailDefaultSender').textContent = sender ? sender.name + ' · ' + sender.from : 'Site default';
    byId('mailConnectionCount').textContent = entries.length;
    byId('mailPendingCount').textContent = result.jobs.filter(job => ['queued','retry'].includes(job.state)).length;
    byId('mailCaptureCount').textContent = result.jobs.filter(job => job.state === 'captured').length;
    byId('mailEnvironmentHint').textContent = result.environment === 'local'
        ? 'Outgoing messages stay in Mail Catcher on this host.'
        : 'Check the selected connection before sending to real recipients.';
    byId('mailSummary').hidden = false;
    for (const link of sidebar.querySelectorAll('[data-mail-view]')) {
        link.hidden = !writable && ['templates','campaigns'].includes(link.dataset.mailView);
    }
}

function activate(view) {
    const refresh = byId('refreshHandler');
    refresh.onclick = event => {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        if (view === 'conversations') {
            event.preventDefault();
            threads.refresh();
        } else if (view === 'templates') {
            event.preventDefault();
            designer.refresh();
        } else if (view === 'history' || view === 'catcher') {
            event.preventDefault();
            void load();
        }
    };
    if (!busy) status.textContent = result.writable ? '' : 'This project is read-only.';
    if (view === 'templates' && initialized.has(view)) designer.resume();
    if (!tools.has(view) || initialized.has(view)) return;
    tools.get(view)(activeFolder,result);
    initialized.add(view);
}

function showReplay(message) {
    replay.hidden = !result.writable || !message || !!message.subscriber || message.action.startsWith('form-hook-')
        || field(replay,'reference').options.length < 2;
}

async function openMessage(id) {
    try {
        const {message} = await request(mailUrl({message:id}));
        if (result.jobs.every(job => job.id !== id)) return;
        selectedMessage = id;
        inspectMessage(message);
        showReplay(message);
        byId('mailPreview').hidden = false;
        field(replay,'to').value = message.recipientCount > 1 ? '' : message.to;
        field(replay,'confirmLive').checked = false;
    } catch (error) {
        status.textContent = error.message;
    }
}

async function load(data) {
    if (busy) return;
    busy = site.inert = byId('mailActions').inert = body.inert = true;
    status.textContent = 'Loading mail…';
    const firstView = body.hidden;
    try {
        result = await request(mailUrl(),data);
        const changedSettings = ['saveConnection','removeConnection','saveDefaults'].includes(data?.action);
        render(firstView || changedSettings);
        if (['saveConnection','removeConnection'].includes(data?.action)) connectionEditor.close();
        body.hidden = false;
        if (changedSettings) {
            for (const view of ['templates','campaigns','conversations']) initialized.delete(view);
        }
        status.textContent = result.notice || (result.writable ? '' : 'This project is read-only.');
    } catch (error) {
        status.textContent = error.message;
        if (firstView) site.hidden = false;
    } finally {
        busy = site.inert = byId('mailActions').inert = body.inert = false;
    }
    if (data && status.textContent) status.scrollIntoView({block:'nearest'});
    if (firstView && !body.hidden) startMailNavigation(sidebar, activate);
}

site.onsubmit = event => {
    event.preventDefault();
    const folder = field(site,'folder').value.trim();
    if (activeFolder !== folder) {
        // A new deployment gets a fresh document, including file inputs, test recipients and pending requests.
        location.assign(routeUrl('mail',folder ? {folder} : {}));
        return;
    }
    void load();
};
field(connection,'mode').onchange = syncConnectionFields;
field(test,'reference').onchange = senderNotice;
field(test,'to').oninput = () => { field(test,'confirmLive').checked = false; };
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
    if (field(settings,'formActions').value === 'live' && result.formActions !== 'live' &&
        !confirm('Enable automatic live email and configured webhook actions from forms on this deployed site?')) return;
    const data = values(settings);
    if (+data.trashDays && +data.trashDays !== result.trashDays &&
        !confirm('Permanently delete submissions, notes and drafts after ' + data.trashDays + ' days in Trash during queue processing?')) return;
    field(settings,'webhook').value = '';
    field(settings,'brevoSecret').value = '';
    field(settings,'postmarkSecret').value = '';
    void load({action:'saveDefaults',...data});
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
replay.oninput = event => {
    if (event.target !== field(replay,'confirmLive')) field(replay,'confirmLive').checked = false;
};
replay.onsubmit = event => {
    event.preventDefault();
    const data = values(replay);
    field(replay,'confirmLive').checked = false;
    void load({action:'replay',id:selectedMessage,...data});
};
byId('mailDiagnose').onclick = () => load({action:'diagnose',reference:field(test,'reference').value || result[result.environment]});
byId('mailProcess').onclick = () => load({action:'process'});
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

const sidebar = startSystemPage({Inbox, Search, SquarePen, Tags, Users, Plug, Upload, X, Download, Play, Send, Trash2, ArrowLeft, ArrowRight, Reply, Forward, Plus, Save, CopyPlus,
    Layers, SlidersHorizontal, FlaskConical, Monitor, Smartphone, FileText, Code, Braces, RotateCcw, FileCode, Mail, Palette, ClipboardPlus, Clock, Paperclip, PenLine, ChevronDown});
site.requestSubmit();
