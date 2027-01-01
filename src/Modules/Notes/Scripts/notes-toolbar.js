import {
    ArrowDownWideNarrow, Bold, CodeXml, Columns2, createElement, FileCode2, FileJson, FileUp, Folder,
    Heading1, Heading2, Heading3, Image, Italic, Link, List, ListOrdered, Pilcrow, Redo2, Save, Search,
    Strikethrough, Table2, Tag, TextQuote, Underline, Undo2, Video,
} from 'lucide';
import { byId } from '../../../Shared/Scripts/api.js';
import { iconButton } from '../../../Shared/Scripts/iconButton.js';

export function prepareNotesToolbar() {
    const format = byId('notesFormat');
    for (const [id, icon] of [
        ['notesSearch', Search], ['notesCategoryFilter', Folder], ['notesTagFilter', Tag],
        ['notesSort', ArrowDownWideNarrow], ['noteCategory', Folder], ['noteTags', Tag],
    ]) byId(id).parentElement.prepend(createElement(icon, {'aria-hidden':'true'}));

    function group() {
        const row = document.createElement('div');
        row.className = 'compactToolbar';
        format.append(row);
        return row;
    }

    const blocks = group();
    for (const [tag, label, icon] of [
        ['p', 'Paragraph', Pilcrow], ['h2', 'Heading 1', Heading1], ['h3', 'Heading 2', Heading2],
        ['h4', 'Heading 3', Heading3], ['blockquote', 'Quote', TextQuote], ['pre', 'Code block', CodeXml],
    ]) {
        const button = iconButton(label, icon);
        button.dataset.command = 'formatBlock';
        button.dataset.block = tag;
        button.setAttribute('aria-pressed', String(tag === 'p'));
        blocks.append(button);
    }

    function commands(entries, toggle = true) {
        const row = group();
        for (const [command, label, icon] of entries) {
            const button = iconButton(label, icon);
            button.dataset.command = command;
            if (toggle) button.setAttribute('aria-pressed', 'false');
            row.append(button);
        }
    }
    commands([['bold', 'Bold', Bold], ['italic', 'Italic', Italic], ['underline', 'Underline', Underline],
        ['strikeThrough', 'Strikethrough', Strikethrough]]);
    commands([['insertUnorderedList', 'Bulleted list', List], ['insertOrderedList', 'Numbered list', ListOrdered]]);

    const insert = group();
    for (const [id, label, icon] of [
        ['Link', 'Insert link', Link], ['Image', 'Insert image', Image], ['Video', 'Insert video', Video],
        ['Table', 'Insert table', Table2], ['Columns', 'Insert columns', Columns2],
    ]) {
        const button = iconButton(label, icon);
        button.id = 'notesAdd' + id;
        if (id === 'Link' || id === 'Video') {
            button.setAttribute('aria-controls', 'notesLinkForm');
            button.setAttribute('aria-expanded', 'false');
        }
        insert.append(button);
    }
    commands([['undo', 'Undo', Undo2], ['redo', 'Redo', Redo2]], false);
    for (const [id, label, icon] of [
        ['Save', 'Save now', Save], ['Import', 'Import JSON', FileUp],
        ['Html', 'Download HTML', FileCode2], ['Json', 'Download JSON', FileJson],
    ]) {
        const button = iconButton(label, icon);
        button.id = 'notes' + id;
        byId('notesFiles').append(button);
    }
}
