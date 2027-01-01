import { Bold, Italic, Underline, Strikethrough, List, ListOrdered, Undo2, Redo2, Link, Unlink, RemoveFormatting } from 'lucide';
import { byId } from '../../../../Shared/Scripts/api.js';
import { iconButton } from '../../../../Shared/Scripts/iconButton.js';

import { webLink, cleanMessage } from '../richText.js';

export function mountComposer(form,status) {
    const editor = byId('mailEditor');
    const bar = byId('mailFormatting');
    const link = byId('mailLink');
    const address = link.querySelector('input');
    const field = key => form.elements.namedItem(key);
    const format = field('format');
    const text = field('text');
    const file = field('file');
    const attachment = byId('mailAttachment');
    const block = document.createElement('select');
    block.setAttribute('aria-label','Paragraph style');
    for (const [tag,name] of [['p','Normal'],['h2','Heading'],['h3','Subheading'],['blockquote','Quote'],['pre','Code']]) {
        block.append(new Option(name,tag));
    }
    let selection, mode;

    function remember() {
        if (form.hidden || editor.hidden) return;
        const active = getSelection();
        if (!active.rangeCount || !editor.contains(active.anchorNode) || !editor.contains(active.focusNode)) return;
        selection = active.getRangeAt(0).cloneRange();
        const element = active.anchorNode.nodeType === Node.TEXT_NODE ? active.anchorNode.parentElement : active.anchorNode;
        block.value = element.closest('h2,h3,blockquote,pre')?.localName || 'p';
        for (const button of bar.querySelectorAll('[aria-pressed]')) {
            button.setAttribute('aria-pressed',String(document.queryCommandState(button.dataset.command)));
        }
    }
    document.addEventListener('selectionchange',remember);
    function focus() {
        if (editor.hidden) return text.focus();
        if (document.activeElement === editor) return;
        editor.focus();
        if (selection && editor.contains(selection.commonAncestorContainer)) {
            const active = getSelection();
            active.removeAllRanges();
            active.addRange(selection);
        }
    }
    function execute(command,value) {
        focus();
        document.execCommand(command,false,value);
        remember();
    }
    function toggleLink(show) {
        link.hidden = !show;
        address.disabled = !show;
        address.value = '';
        address.setCustomValidity('');
        if (show) { remember(); address.focus(); }
    }
    function applyLink() {
        const href = webLink(address.value.trim());
        if (!href) {
            address.setCustomValidity('Enter a full HTTP or HTTPS address without credentials.');
            address.reportValidity();
            return;
        }
        toggleLink(false);
        if (selection && !selection.collapsed) execute('createLink',href);
        else {
            const a = document.createElement('a');
            a.href = a.textContent = href;
            execute('insertHTML',a.outerHTML);
        }
    }
    address.oninput = () => address.setCustomValidity('');
    address.onkeydown = event => {
        if (event.key === 'Enter') { event.preventDefault(); applyLink(); }
        if (event.key === 'Escape') { toggleLink(false); focus(); }
    };
    link.querySelector('button').onclick = applyLink;
    link.lastElementChild.onclick = () => { toggleLink(false); focus(); };
    block.onchange = () => execute('formatBlock',block.value);
    for (const [name,icon,command,toggle] of [
        ['Undo',Undo2,'undo'],['Redo',Redo2,'redo'],
        ['Bold',Bold,'bold',true],['Italic',Italic,'italic',true],['Underline',Underline,'underline',true],
        ['Strikethrough',Strikethrough,'strikeThrough',true],
        ['Insert link',Link,'createLink'],['Remove link',Unlink,'unlink'],
        ['Numbered list',ListOrdered,'insertOrderedList',true],['Bulleted list',List,'insertUnorderedList',true],
        ['Clear formatting',RemoveFormatting,'removeFormat'],
    ]) {
        if (command === 'bold') bar.append(block);
        const button = iconButton(name,icon,() => command === 'createLink' ? toggleLink(link.hidden) : execute(command));
        button.onmousedown = event => {
            remember();
            event.preventDefault();
        };
        if (toggle) {
            button.dataset.command = command;
            button.setAttribute('aria-pressed','false');
        }
        bar.append(button);
    }

    editor.onpaste = event => {
        event.preventDefault();
        const markup = event.clipboardData.getData('text/html');
        if (markup) document.execCommand('insertHTML',false,cleanMessage(markup).innerHTML);
        else document.execCommand('insertText',false,event.clipboardData.getData('text/plain'));
    };
    editor.ondrop = event => event.preventDefault();
    editor.onkeydown = event => {
        if (!(event.ctrlKey || event.metaKey)) return;
        if (event.key.toLowerCase() === 'k') { event.preventDefault(); toggleLink(true); }
        if (event.key.toLowerCase() === 's') { event.preventDefault(); byId('mailSaveThreadDraft').click(); }
    };
    function sync() {
        if (mode === 'rich') text.value = editor.textContent.trim() ? cleanMessage(editor.innerHTML).innerHTML : '';
    }
    function display() {
        selection = null;
        block.value = 'p';
        for (const button of bar.querySelectorAll('[aria-pressed]')) button.setAttribute('aria-pressed','false');
        toggleLink(false);
        mode = format.value;
        editor.hidden = bar.hidden = mode !== 'rich';
        text.hidden = !editor.hidden;
        text.required = editor.hidden;
        editor.replaceChildren();
        if (!editor.hidden) editor.append(...cleanMessage(text.value).childNodes);
    }
    format.onchange = () => {
        sync();
        if (format.value === 'text' && text.value) {
            if (!confirm('Convert this message to plain text and remove formatting?')) {
                format.value = mode;
                return;
            }
            text.value = mode === 'rich' ? editor.innerText : cleanMessage(text.value).textContent;
        } else if (mode === 'text') {
            const plain = document.createElement('div');
            plain.textContent = text.value;
            text.value = plain.innerHTML.replace(/\n/g,'<br>');
        }
        display();
        focus();
    };
    const extras = form.querySelectorAll('#mailSendBar [aria-controls]');
    for (const button of extras) {
        const row = byId(button.getAttribute('aria-controls'));
        button.onclick = () => {
            if (!row.hidden && row.id === 'mailSignature' && field('signature').value) {
                if (!confirm('Remove this signature from the message?')) return;
                field('signature').value = '';
                field('signature').dispatchEvent(new Event('input',{bubbles:true}));
            }
            row.hidden = !row.hidden;
            button.setAttribute('aria-expanded',String(!row.hidden));
            if (!row.hidden) row.querySelector('input,textarea').focus();
            else if (row.id === 'mailSchedule') {
                field('scheduled').value = '';
                field('scheduled').dispatchEvent(new Event('change'));
            }
        };
    }
    byId('mailAttach').onclick = () => file.click();
    file.onchange = () => {
        attachment.hidden = !file.files.length;
        attachment.firstElementChild.textContent = file.files[0]?.name || '';
    };
    attachment.querySelector('button').onclick = () => {
        file.value = '';
        file.onchange();
        byId('mailAttach').focus();
    };
    return {
        display,focus,sync,
        reset() {
            display();
            for (const button of extras) {
                const row = byId(button.getAttribute('aria-controls'));
                row.hidden = !row.querySelector('input,textarea').value;
                button.setAttribute('aria-expanded',String(!row.hidden));
            }
            file.onchange();
        },
        valid() {
            if (!link.hidden) {
                status.textContent = 'Apply or cancel the link before sending.';
                address.focus();
                return false;
            }
            sync();
            if (text.value.trim()) return true;
            status.textContent = 'Write a message before sending.';
            focus();
            return false;
        },
    };
}
