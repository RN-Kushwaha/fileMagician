/**
 * Render live Markdown and CSV views from the active Ace document. Construct
 * preview nodes explicitly so embedded HTML and remote images stay inert.
 */
import { marked } from 'marked';
import Papa from 'papaparse';
import { grid } from './grid.js';
import { preference } from '../../../Shared/Scripts/preferences.js';

function markdown(parent, tokens) {
    const elements = {paragraph:'p', strong:'strong', em:'em', del:'del', blockquote:'blockquote',
        code:'pre', codespan:'code', hr:'hr', br:'br'};
    for (const token of tokens) {
        if (token.type === 'space') continue;
        if (token.type === 'list') {
            const list = document.createElement(token.ordered ? 'ol' : 'ul');
            if (token.ordered) list.start = token.start;
            for (const item of token.items) {
                const li = document.createElement('li');
                if (item.task) li.append(item.checked ? '☑ ' : '☐ ');
                markdown(li, item.tokens);
                list.append(li);
            }
            parent.append(list);
        } else if (token.type === 'table') {
            const table = document.createElement('table');
            for (const row of [token.header, ...token.rows]) {
                const tr = table.insertRow();
                for (const cell of row) {
                    const td = document.createElement(cell.header ? 'th' : 'td');
                    markdown(td, cell.tokens);
                    tr.append(td);
                }
            }
            parent.append(table);
        } else {
            const tag = token.type === 'heading' ? 'h' + token.depth : elements[token.type];
            let target = parent;
            if (tag) {
                target = document.createElement(tag);
                parent.append(target);
            } else if (token.type === 'link' && /^https?:\/\//i.test(token.href)) {
                target = document.createElement('a');
                target.href = token.href;
                target.target = '_blank';
                target.rel = 'noopener noreferrer';
                parent.append(target);
            }
            if (token.tokens) markdown(target, token.tokens);
            else if (token.text) target.append(token.text);
        }
    }
}

export function preview(panel, extension, text, update) {
    panel.className = extension === 'md' ? 'prose' : extension === 'json' ? 'jsonPreview' : 'sheet';
    panel.replaceChildren();
    if (text.length > 512000) {
        panel.textContent = 'Preview is limited to 512,000 characters. Continue editing the source.';
        return;
    }
    if (extension === 'md') {
        markdown(panel, marked.lexer(text));
        return;
    }
    if (extension === 'json') {
        let formatted;
        try { formatted = JSON.stringify(JSON.parse(text), null, preference('json.indent','2') === '4' ? 4 : 2); }
        catch { panel.textContent = 'Invalid JSON. Correct the source to view it.'; return; }
        const search = document.createElement('input');
        search.type = 'search';
        search.placeholder = 'Filter formatted lines';
        search.setAttribute('aria-label', 'Filter JSON lines');
        const output = document.createElement('pre');
        function filter() {
            const term = search.value.toLocaleLowerCase();
            output.textContent = term ? formatted.split('\n').filter(line => line.toLocaleLowerCase().includes(term)).join('\n') : formatted;
        }
        search.addEventListener('input', filter);
        panel.append(search, output);
        filter();
        return;
    }
    // Leave room for a final empty record and never edit a truncated parse.
    const parsed = Papa.parse(text, {delimitersToGuess: [',',';','\t','|'], preview: 5002});
    if (parsed.errors.some(error => error.type === 'Quotes')) {
        panel.textContent = 'Check the quotation marks in the CSV source.';
        return;
    }
    const rows = parsed.data;
    const newline = parsed.meta.linebreak || '\n';
    const trailing = text.endsWith(newline);
    if (trailing) rows.pop();
    if (!rows.length) rows.push(['']);
    if (parsed.meta.truncated || rows.length > 5000 || rows.some(row => row.length > 128)) {
        panel.textContent = 'Grid editing supports up to 5,000 rows and 128 columns.';
        return;
    }
    grid(panel, rows, () => {
        const csv = Papa.unparse(rows, {delimiter: parsed.meta.delimiter, newline});
        update((text.startsWith('\uFEFF') ? '\uFEFF' : '') + csv + (trailing ? newline : ''));
    });
}
