import { createElement, X } from 'lucide';
import { byId } from '../../../Shared/Scripts/api.js';
import { uniqueLabels } from './notebook.js';

export function noteFields(onChange) {
    const category = byId('noteCategory');
    const input = byId('noteTags');
    const chips = byId('noteTagChips');
    let tags = [];

    function values() {
        return uniqueLabels([...tags, ...input.value.split(',')]);
    }

    function render(next) {
        tags = next;
        input.value = '';
        chips.replaceChildren();
        for (const tag of tags) {
            const button = document.createElement('button');
            button.type = 'button';
            button.title = 'Remove tag ' + tag;
            button.setAttribute('aria-label', button.title);
            button.append(tag, createElement(X, {'aria-hidden':'true'}));
            button.onpointerdown = event => event.preventDefault();
            button.onclick = () => {
                render(values().filter(item => item !== tag));
                input.focus();
                onChange();
            };
            chips.append(button);
        }
    }

    function commit() {
        if (!input.value) return;
        render(values());
        onChange();
    }
    category.oninput = onChange;
    input.oninput = event => {
        if (!event.isComposing && input.value.endsWith(',')) commit();
        else onChange();
    };
    input.onblur = commit;
    input.onkeydown = event => {
        if (event.isComposing) return;
        if (event.key === 'Enter') {
            event.preventDefault();
            commit();
        } else if (event.key === 'Backspace' && !input.value && tags.length) {
            render(tags.slice(0, -1));
            onChange();
        }
    };

    return {
        set(note) {
            category.value = note?.category ?? '';
            render(note?.tags ?? []);
        },
        snapshot: () => JSON.stringify([category.value.trim(), values()]),
        metadata() {
            const name = category.value.trim();
            const labels = values();
            return {...(name && {category:name}), ...(labels.length && {tags:labels})};
        },
    };
}
