import { routeUrl } from './routes.js';

const token = document.querySelector('meta[name="csrf-token"]');
export let csrf = token?.content;

const notice = document.getElementById('sessionNotice');
const warningTime = 120_000;
const activityInterval = 60_000;
let check;
let hasDatabaseDraft = () => false;
let hasUnprotectedBuilderDraft = () => !!document.querySelector('#builder[data-unsaved]');
let discardConfirmed = false;

/** Use the current session token for both form-encoded and multipart writes. */
export function sessionFetch(url, options = {}) {
    const method = (options.method ?? 'GET').toUpperCase();
    const headers = new Headers(options.headers);
    if (method !== 'GET' && method !== 'HEAD') {
        if (!csrf) throw new Error('Reload this page before making changes.');
        headers.set('X-CSRF-Token', csrf);
    } else {
        headers.delete('X-CSRF-Token');
    }
    return fetch(url, {...options, method, headers, mode:'same-origin', credentials:'same-origin'});
}

export function checkSession() {
    return check?.();
}

export function protectDatabaseDrafts(hasDraft) {
    hasDatabaseDraft = hasDraft;
}

export function protectBuilderDrafts(hasUnprotectedDraft) {
    hasUnprotectedBuilderDraft = hasUnprotectedDraft;
}

export function allowDiscardingDrafts() {
    discardConfirmed = true;
}

if (notice) {
    const message = notice.querySelector('p');
    const keep = notice.querySelector('button');
    const signIn = notice.querySelector('a');
    let deadline = Date.now() + Number(notice.dataset.expiresIn) * 1000;
    let renewable = notice.dataset.renewable === '1';
    let state = 'active';
    let nextActivity = Date.now() + activityInterval;
    let timer;
    let pending;
    let renewalFailed = false;

    function placeNotice() {
        const parent = [...document.querySelectorAll('dialog:modal')].at(-1) ?? document.body;
        if (notice.parentElement === parent) return;
        const open = notice.matches(':popover-open');
        if (open) notice.hidePopover();
        parent.append(notice);
        if (open) notice.showPopover();
    }

    function render() {
        const remaining = deadline - Date.now();
        if (state === 'active' && remaining > warningTime) {
            if (notice.matches(':popover-open')) notice.hidePopover();
            return;
        }
        const ended = state === 'expired' || remaining <= 0;
        keep.hidden = state !== 'active' || ended || !renewable;
        signIn.hidden = state === 'changed' || !keep.hidden;
        const text = state === 'changed'
            ? 'The workspace or account changed. Keep this tab open to recover your edits.'
            : ended ? 'Your session expired. Sign in in a new tab, then return here to save your changes.'
            : renewable ? (renewalFailed ? 'Could not renew your session. Try again before it expires.' : 'Your session is about to expire.')
            : 'Your session is reaching its maximum duration. Sign in again in a new tab to keep working here.';
        if (message.textContent !== text) message.textContent = text;
        placeNotice();
        if (!notice.matches(':popover-open')) notice.showPopover();
    }

    function schedule() {
        clearTimeout(timer);
        if (state !== 'active') return;
        const remaining = deadline - Date.now();
        if (remaining > 0) {
            const delay = remaining > warningTime ? remaining - warningTime : remaining;
            timer = setTimeout(() => refresh(), delay);
        }
    }

    async function exchange(renew) {
        const response = await sessionFetch(routeUrl('session'), {
            method: renew ? 'POST' : 'GET',
            signal: AbortSignal.timeout(10000),
        });
        if (renew && response.status === 403) return exchange(false);
        if (response.status === 401) {
            state = 'expired';
            return;
        }
        if (!response.ok) throw new Error('Could not check the session.');
        const session = await response.json();
        if (session.scope !== notice.dataset.scope) {
            state = 'changed';
            return;
        }
        if (csrf !== session.csrf) {
            for (const input of document.querySelectorAll('input[name="csrf"]')) {
                if (input.value === csrf) input.value = session.csrf;
            }
            csrf = token.content = session.csrf;
        }
        deadline = Date.now() + (session.deadline - session.serverTime) * 1000;
        renewable = session.renewable;
        state = 'active';
    }

    function refresh(renew = false) {
        if (pending || state === 'changed') return pending;
        pending = exchange(renew).then(() => { renewalFailed = false; }, () => { renewalFailed ||= renew; }).finally(() => {
            pending = undefined;
            render();
            schedule();
        });
        return pending;
    }
    check = refresh;

    keep.onclick = async () => {
        keep.disabled = true;
        await pending;
        if (state === 'active') await refresh(true);
        keep.disabled = false;
    };
    document.addEventListener('focusin', () => {
        if (notice.matches(':popover-open')) placeNotice();
    });
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refresh();
    });
    addEventListener('focus', () => refresh());
    addEventListener('pageshow', event => { if (event.persisted) refresh(); });
    for (const type of ['keydown', 'input', 'pointerdown', 'wheel']) {
        document.addEventListener(type, event => {
            if (document.hidden || !event.isTrusted || pending || state !== 'active'
                || notice.contains(event.target) || Date.now() < nextActivity) return;
            nextActivity = Date.now() + activityInterval;
            refresh(true);
        }, {capture:true, passive:true});
    }
    addEventListener('beforeunload', event => {
        if (discardConfirmed || (!document.querySelector('.tab.unsaved, .officeDraft.dirty, #notesPanel[data-unsaved], body.studio[data-unsaved]')
            && !hasDatabaseDraft() && !hasUnprotectedBuilderDraft())) return;
        event.preventDefault();
        event.returnValue = '';
    });
    render();
    schedule();
}
