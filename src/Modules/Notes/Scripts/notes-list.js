import { createElement, Folder, Pencil, Pin, PinOff, Tag, Trash2 } from 'lucide';
import { byId } from '../../../Shared/Scripts/api.js';
import { iconButton } from '../../../Shared/Scripts/iconButton.js';
import { dateTimeLabel } from '../../../Shared/Scripts/datetime.js';
import { matchingNotes, normalize, uniqueLabels } from './notebook.js';

const pageSize = 50;
function noteTime(updated, prefix = '') {
    const time = dateTimeLabel(document.createElement('time'), updated / 1000, prefix);
    time.dateTime = new Date(updated).toISOString();
    return time;
}

function options(filter, suggestions, placeholder, values, reset) {
    const previous = reset ? '' : filter.value;
    const labels = uniqueLabels(values).sort((a, b) => a.localeCompare(b));
    const choices = document.createDocumentFragment();
    const hints = document.createDocumentFragment();
    choices.append(new Option(placeholder, ''));
    for (const label of labels) {
        const key = normalize(label);
        choices.append(new Option(label, key, false, key === previous));
        hints.append(new Option(label, label));
    }
    filter.replaceChildren(choices);
    suggestions.replaceChildren(hints);
    filter.disabled = !labels.length;
}

function rowDetails(note) {
    const details = document.createElement('span');
    details.className = 'noteSummary';
    if (note.category) {
        const category = document.createElement('span');
        category.className = 'noteCategory';
        category.textContent = note.category;
        details.append(category);
    }
    if (note.tags.length) {
        const tags = document.createElement('span');
        tags.append(createElement(Tag, {'aria-hidden':'true'}), note.tags[0]);
        if (note.tags.length > 1) tags.append(' +' + (note.tags.length - 1));
        details.append(tags);
    }
    return details;
}

export function notesList({onSelect, onBack, onEdit, onDelete, onPin}) {
    const panel = byId('notesPanel');
    const list = byId('notesList');
    const search = byId('notesSearch');
    const sort = byId('notesSort');
    const category = byId('notesCategoryFilter');
    const tag = byId('notesTagFilter');
    const labels = byId('notesLabels');
    const updated = byId('notesUpdated');
    const empty = byId('notesEmpty');
    const clear = byId('notesClear');
    const count = byId('notesCount');
    const previous = byId('notesPrevious');
    const next = byId('notesNext');
    let notes = [];
    let results = [];
    let start = 0;
    let selected;
    const pinButtons = new Map();

    function pinButton(note, inReader = false) {
        const button = iconButton(note.pinned ? 'Unpin note' : 'Pin note', note.pinned ? PinOff : Pin);
        button.classList.toggle('isPinned', note.pinned);
        button.onclick = async () => {
            const replacement = await onPin(note, button);
            if (!replacement || !panel.hasAttribute('open')) return;
            if (inReader) panel.setAttribute('data-detail', '');
            const target = inReader ? byId('notesPin') : pinButtons.get(replacement);
            (target ?? list.querySelector('[aria-current]'))?.focus();
        };
        return button;
    }

    function showNote(note) {
        byId('notesPin')?.remove();
        if (note) {
            const pin = pinButton(note, true);
            pin.id = 'notesPin';
            byId('notesEdit').before(pin);
        }
        labels.replaceChildren();
        updated.replaceChildren();
        if (note?.updated) updated.append(noteTime(note.updated, 'Updated '));
        function addFilter(value, filter, icon) {
            const button = document.createElement('button');
            button.type = 'button';
            if (filter === category) button.className = 'noteCategory';
            button.title = 'Filter by ' + value;
            button.append(createElement(icon, {'aria-hidden':'true'}), value);
            button.onclick = () => {
                filter.value = normalize(value);
                render(note);
                filter.focus();
            };
            labels.append(button);
        }
        if (note?.category) addFilter(note.category, category, Folder);
        for (const value of note?.tags ?? []) addFilter(value, tag, Tag);
        onSelect(note);
    }

    function select(note, button) {
        list.querySelector('[aria-current]')?.removeAttribute('aria-current');
        button.setAttribute('aria-current', 'true');
        selected = note;
        panel.toggleAttribute('data-detail', true);
        showNote(note);
        if (byId('notesBack').offsetWidth) byId('notesHeading').focus();
    }

    function noteRow(note) {
        const item = document.createElement('li');
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'noteOpen';
        button.title = note.label;
        if (note === selected) button.setAttribute('aria-current', 'true');
        const label = document.createElement('strong');
        label.textContent = note.label;
        if (note.pinned) label.prepend(createElement(Pin, {'aria-label':'Pinned', role:'img'}));
        button.append(label);
        if (note.updated) button.append(noteTime(note.updated));

        const preview = document.createElement('span');
        preview.className = 'notePreview';
        if (note.snippet) {
            const snippet = document.createElement('span');
            snippet.textContent = note.snippet;
            preview.append(snippet);
        }
        if (note.category || note.tags.length) preview.append(rowDetails(note));
        button.append(preview);
        button.onclick = () => select(note, button);

        const actions = document.createElement('div');
        actions.className = 'noteRowActions';
        actions.setAttribute('role', 'group');
        actions.setAttribute('aria-label', note.label);
        const pin = pinButton(note);
        pinButtons.set(note, pin);
        const edit = iconButton('Edit note', Pencil, () => onEdit(note));
        const remove = iconButton('Delete note', Trash2, () => onDelete(note, remove));
        remove.classList.add('danger');
        actions.append(pin, edit, remove);
        item.append(button, actions);
        return item;
    }

    function renderPage(index, preferred) {
        start = index;
        selected = preferred ?? results[start];
        const end = Math.min(results.length, start + pageSize);
        const paged = results.length > pageSize;
        byId('notesPages').hidden = !paged;
        previous.disabled = start === 0;
        next.disabled = end === results.length;
        panel.removeAttribute('data-detail');
        byId('notesFilters').hidden = !notes.length;
        for (const picker of [category, tag, sort]) {
            picker.title = picker.getAttribute('aria-label') + ' · ' + picker.selectedOptions[0].textContent;
        }
        byId('notesWorkspace').hidden = !results.length;
        empty.hidden = !!results.length;
        clear.hidden = !notes.length;
        empty.querySelector('h3').textContent = notes.length ? 'No matching notes' : 'No notes yet';
        empty.querySelector('p').textContent = notes.length ? 'Clear the filters or try a different search.' : 'Select + to create your first note.';
        count.textContent = paged ? (start + 1) + '–' + end + ' of ' + results.length + ' notes'
            : results.length + (results.length === 1 ? ' note' : ' notes');
        const rows = document.createDocumentFragment();
        pinButtons.clear();
        for (const note of results.slice(start, end)) rows.append(noteRow(note));
        list.replaceChildren(rows);
        list.scrollTop = 0;
        list.querySelector('[aria-current]')?.scrollIntoView({block:'nearest', behavior:'instant'});
        showNote(selected);
    }

    function render(preferred) {
        results = matchingNotes(notes, search.value, sort.value, category.value, tag.value);
        const index = results.indexOf(preferred);
        if (index < 0) renderPage(0);
        else renderPage(index - index % pageSize, preferred);
    }

    previous.onclick = () => renderPage(start - pageSize);
    next.onclick = () => renderPage(start + pageSize);
    search.oninput = category.onchange = tag.onchange = () => render();
    sort.onchange = () => render(selected);
    clear.onclick = () => {
        search.value = category.value = tag.value = '';
        render();
        search.focus();
    };
    byId('notesBack').onclick = () => {
        panel.removeAttribute('data-detail');
        onBack();
        list.querySelector('[aria-current]')?.focus();
    };
    return (entries, preferred, reset = false) => {
        notes = entries;
        options(category, byId('noteCategories'), 'All categories', notes.map(note => note.category), reset);
        options(tag, byId('noteTagOptions'), 'All tags', notes.flatMap(note => note.tags), reset);
        if (reset || (preferred && !matchingNotes([preferred], search.value, sort.value, category.value, tag.value).length)) {
            search.value = category.value = tag.value = '';
        }
        render(preferred ?? null);
    };
}
