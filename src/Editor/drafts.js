// Browser recovery is opt-in for each signed-in workspace.
const prefix = 'fileMagician.editorDrafts.v1:' + document.body.dataset.draftScope + ':';
const preference = prefix + 'enabled';
const lifetime = 7 * 86400000;

export function draftsEnabled() {
    try { return localStorage.getItem(preference) === '1'; }
    catch { return false; }
}

export function setDraftsEnabled(enabled) {
    if (enabled) localStorage.setItem(preference, '1');
    else {
        localStorage.removeItem(preference);
        for (const {key} of drafts()) removeDraft(key);
    }
}

function eligible(path) {
    return !/(?:^|\/)(?:\.[^/]+|[^/]*(?:credential|secret|password|private[-_]?key)[^/]*)(?:\/|$)|\.(?:env|ini|log|key|pem|pfx|p12|sql)$/i.test(path);
}

export function storeDraft(key, draft) {
    if (!draftsEnabled() || !eligible(draft.id) || draft.text.length + draft.base.length > 524288) {
        removeDraft(key);
        return false;
    }
    try {
        localStorage.setItem(prefix + key, JSON.stringify({...draft, updated:Date.now()}));
        return true;
    } catch { return false; }
}

export function removeDraft(key) {
    if (key) try { localStorage.removeItem(prefix + key); } catch { /* Storage may be blocked. */ }
}

export function drafts() {
    const entries = [];
    try {
        for (const name of Object.keys(localStorage)) {
            if (!name.startsWith(prefix) || name === preference) continue;
            const key = name.slice(prefix.length);
            const draft = JSON.parse(localStorage.getItem(name));
            if (draft?.updated > Date.now() - lifetime && typeof draft.id === 'string'
                && typeof draft.text === 'string' && typeof draft.base === 'string' && eligible(draft.id)) {
                entries.push({...draft,key});
            } else removeDraft(key);
        }
    } catch { /* Recovery is optional when the browser blocks storage. */ }
    return entries.sort((a,b) => b.updated - a.updated);
}
