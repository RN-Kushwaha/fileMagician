const prefix = 'fileMagician.builderDraft.v1:' + document.body.dataset.builderDraftKey + ':';
const ownKey = prefix + (globalThis.crypto?.randomUUID?.() ?? Date.now() + '-' + Math.random());
let previousKey;

export function removeLocalDrafts() {
    try {
        for (const key of Object.keys(localStorage)) if (key.startsWith(prefix)) localStorage.removeItem(key);
    } catch { /* Browser storage may be unavailable. */ }
    previousKey = undefined;
}

export function recoverLocalDraft(savedText) {
    try {
        const entries = Object.keys(localStorage).filter(key => key.startsWith(prefix)).flatMap(key => {
            try {
                const entry = JSON.parse(localStorage.getItem(key));
                if (entry?.text === savedText) localStorage.removeItem(key);
                else if (typeof entry?.text === 'string') return [{...entry,key}];
            } catch { /* Ignore a malformed backup. */ }
            return [];
        });
        return entries.sort((a,b) => b.updated - a.updated)[0];
    } catch { return undefined; }
}

export function adoptLocalDraft(entry) {
    previousKey = entry.key;
}

export function writeLocalDraft(text, savedText, revision, page) {
    try {
        if (text !== savedText) {
            localStorage.setItem(ownKey, JSON.stringify({text,revision,page,updated:Date.now()}));
        } else localStorage.removeItem(ownKey);
        if (previousKey) {
            localStorage.removeItem(previousKey);
            previousKey = undefined;
        }
        return true;
    } catch { return false; }
}
