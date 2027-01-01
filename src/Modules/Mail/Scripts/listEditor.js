import { mailDetail } from './navigation.js';
import { createElement, Plus } from 'lucide';
import { byId } from '../../../Shared/Scripts/api.js';

export function statusBadge(value) {
    const badge = document.createElement('span');
    badge.className = 'mailBadge';
    badge.textContent = badge.dataset.state = value;
    return badge;
}

export function emptyList(icon, title, hint) {
    const empty = document.createElement('div');
    empty.className = 'listEmpty';
    const heading = document.createElement('h3');
    heading.textContent = title;
    const description = document.createElement('p');
    description.textContent = hint;
    empty.append(createElement(icon,{'aria-hidden':'true'}),heading,description);
    return empty;
}

// Keep the list mounted so that its filter, column choices and page survive editing.
export function listEditor(list, editor, add, empty, reset) {
    const back = byId(list.id + 'Back');
    const create = document.createElement('button');
    create.className = 'primary';
    create.append(createElement(Plus,{'aria-hidden':'true'}),add.getAttribute('aria-label'));
    empty.append(create);
    let writable = false;
    function show(editing, focus = false) {
        editor.hidden = back.parentElement.hidden = !editing;
        list.hidden = editing;
        add.hidden = editing || !writable;
        create.hidden = !writable;
        if (focus) {
            const target = editing ? editor.querySelector('input:enabled:not([type=hidden],[readonly],[hidden] *)') :
                writable ? add : list.querySelector('input');
            target?.focus({preventScroll:true});
            list.closest('main').scrollTop = 0;
        }
    }
    function open() {
        show(true,true);
        mailDetail(editor, show);
    }
    function close(focus = false) {
        if (editor.hidden) return;
        show(false,focus);
        mailDetail(editor,null);
    }
    back.onclick = () => {
        reset();
        close(true);
    };
    create.onclick = () => add.click();
    add.onclick = () => {
        reset();
        open();
    };
    return {
        open,close,
        allow(value) {
            writable = value;
            show(!editor.hidden);
        },
    };
}
