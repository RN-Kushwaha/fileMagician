import { noteByteLimit, readNote } from './notes-format.js';

const titles = new Intl.Collator(undefined, {sensitivity:'base', numeric:true});
export const normalize = text => text.trim().replace(/\s+/g, ' ').toLocaleLowerCase();
const prefix = 'fileMagician:notebook:1\n';

export function uniqueLabels(labels) {
    const seen = new Map();
    for (const label of labels) {
        const key = normalize(label);
        if (key && !seen.has(key)) seen.set(key, label.trim());
    }
    return [...seen.values()];
}

export function noteMetadata({category = '', tags = []}) {
    if (typeof category !== 'string' || category.length > 64 || !Array.isArray(tags)
        || !tags.every(tag => typeof tag === 'string' && tag.length <= 256)
        || /[\r\n]/.test(category) || tags.some(tag => /[\r\n,]/.test(tag))) {
        throw new Error('Invalid note category or tags.');
    }
    const labels = uniqueLabels(tags);
    if (labels.length > 50) throw new Error('Use up to 50 tags per note. Remove a tag to save.');
    return {...(category.trim() && {category:category.trim()}), ...(labels.length && {tags:labels})};
}

// Keep the stored body intact when a different note changes, including legacy plain text.
export function indexNote(note) {
    const {title, text, updated} = note;
    const {category = '', tags = []} = noteMetadata(note);
    const template = document.createElement('template');
    template.innerHTML = readNote(text);
    const content = template.content;
    for (const block of content.querySelectorAll('p,div,br,li,h2,h3,h4,pre,blockquote,td,th')) block.after('\n');
    const body = content.textContent.trim();
    const firstLine = body.split('\n', 1)[0].trim();
    const label = title.trim() || firstLine.slice(0, 100) || (content.querySelector('img') ? 'Image' :
        content.querySelector('video') ? 'Video' : 'Untitled note');
    const snippet = (title.trim() ? body : body.slice(label.length)).replace(/\s+/g, ' ').trim().slice(0, 160);
    const search = normalize([label, body, category, ...tags].join(' '));
    return {title, text, updated, category, tags, label, snippet, search, pinned:note.pinned === true};
}

export function readNotebook(value) {
    if (!value) return [];
    if (!value.startsWith(prefix)) return [indexNote({title:'', text:value, updated:0})];
    let entries;
    try {
        entries = JSON.parse(value.slice(prefix.length));
    } catch {
        throw new Error('Could not read the saved notebook.');
    }
    if (!Array.isArray(entries) || !entries.every(note => typeof note?.title === 'string'
        && typeof note.text === 'string' && Number.isSafeInteger(note.updated) && note.updated >= 0 && Number.isFinite(new Date(note.updated).getTime()))) {
        throw new Error('Invalid saved notebook.');
    }
    return entries.map(indexNote);
}

export function writeNotebook(notes) {
    if (!notes.length) return '';
    const text = prefix + JSON.stringify(notes.map(({title, text, updated, category, tags, pinned}) => ({
        title, text, updated, ...noteMetadata({category, tags}), ...(pinned && {pinned:true}),
    })));
    if (new TextEncoder().encode(text).length > noteByteLimit) {
        throw new Error('Notebook exceeds 2 MiB. Remove an image or download your draft.');
    }
    return text;
}

export function matchingNotes(notes, query, sort, category, tag) {
    const term = normalize(query);
    const matches = notes.filter(note => note.search.includes(term)
        && (!category || normalize(note.category) === category)
        && (!tag || note.tags.some(item => normalize(item) === tag)));
    return matches.sort((a, b) => {
        if (a.pinned !== b.pinned) return a.pinned ? -1 : 1;
        if (sort === 'az' || sort === 'za') {
            return titles.compare(a.label, b.label) * (sort === 'az' ? 1 : -1);
        }
        return sort === 'oldest' ? a.updated - b.updated : b.updated - a.updated;
    });
}
