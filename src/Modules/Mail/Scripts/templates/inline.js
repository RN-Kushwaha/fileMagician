import { Bold, Italic, Underline, Strikethrough, Link, Unlink, RemoveFormatting } from 'lucide';
import { showPanel, hidePanel } from '../../../../Shared/Scripts/panels.js';
import { iconButton } from '../../../../Shared/Scripts/iconButton.js';
import { cleanMessage, webLink } from '../richText.js';

export const supportsRich = block => ['header','text','footer'].includes(block.type);

export function populate(field,block,key) {
    if (key === 'text' && block.rich) field.replaceChildren(...cleanMessage(block.rich,true).childNodes);
    else field.textContent = block[key] || '';
}

function editLink(trigger,initial,apply) {
    const panel = document.getElementById('emailLinkPanel');
    const form = panel.querySelector('form');
    const address = panel.querySelector('input');
    const error = panel.querySelector('[role=alert]');
    panel.querySelector('h2').textContent = initial ? 'Edit link' : 'Insert link';
    address.value = initial;
    address.oninput = () => {
        error.hidden = true;
        address.removeAttribute('aria-invalid');
    };
    address.oninput();
    form.onreset = () => hidePanel(panel);
    form.onsubmit = event => {
        event.preventDefault();
        const href = webLink(address.value.trim());
        if (!href) {
            error.textContent = 'Use a valid HTTP or HTTPS URL.';
            error.hidden = false;
            address.setAttribute('aria-invalid','true');
            address.focus();
            return;
        }
        hidePanel(panel);
        apply(href);
    };
    showPanel(panel,trigger);
    address.focus();
    address.select();
}

// A toolbar can follow the active field on the canvas or belong to one inspector card.
export function formatting(bar,changeType,compact = false) {
    let field, selection;
    const style = document.createElement('select');
    style.setAttribute('aria-label','Block style');
    style.append(new Option('Paragraph','text'),new Option('Heading','header'));
    style.onchange = () => changeType(style.value);
    bar.append(style);
    const commands = [
        ['Bold',Bold,'bold'],['Italic',Italic,'italic'],['Underline',Underline,'underline'],
        ['Strikethrough',Strikethrough,'strikeThrough'],['Insert link',Link,'createLink'],
        ['Remove link',Unlink,'unlink'],['Clear formatting',RemoveFormatting,'removeFormat'],
    ];
    function remember() {
        if (!field) return;
        const doc = field.ownerDocument;
        const range = doc.getSelection();
        if (!range?.rangeCount || !field.contains(range.anchorNode) || !field.contains(range.focusNode)) return;
        selection = range.getRangeAt(0).cloneRange();
        for (const button of bar.querySelectorAll('[data-command]')) {
            button.setAttribute('aria-pressed',String(doc.queryCommandState(button.dataset.command)));
        }
    }
    function execute(command,value) {
        if (!field?.isConnected) return;
        const doc = field.ownerDocument;
        field.focus({preventScroll:true});
        if (selection && field.contains(selection.commonAncestorContainer)) {
            const active = doc.getSelection();
            active.removeAllRanges();
            active.addRange(selection);
        }
        doc.execCommand(command,false,value);
        remember();
    }
    for (const [name,icon,command] of commands) {
        if (compact && ['strikeThrough','createLink','unlink'].includes(command)) continue;
        const button = iconButton(name,icon,() => {
            if (command !== 'createLink') return execute(command);
            const node = selection?.startContainer;
            const anchor = (node?.parentElement?.closest('a') || node?.closest?.('a'));
            const target = field;
            const range = selection?.cloneRange();
            editLink(button,anchor?.getAttribute('href') || '',href => {
                if (target !== field || !field?.isConnected) return;
                selection = range;
                if (anchor && field.contains(anchor)) selection.selectNodeContents(anchor);
                if (selection && !selection.collapsed) return execute(command,href);
                const link = document.createElement('a');
                link.href = link.textContent = href;
                execute('insertHTML',link.outerHTML);
            });
        });
        if (['bold','italic','underline','strikeThrough'].includes(command)) button.dataset.command = command;
        button.onmousedown = event => { remember(); event.preventDefault(); };
        bar.append(button);
    }
    return {
        activate(target,block) {
            if (target !== field) selection = null;
            field = target;
            style.hidden = !block || !['header','text'].includes(block.type);
            if (block) style.value = block.type;
            for (const button of bar.querySelectorAll('button')) button.disabled = !target;
            remember();
        },
        remember,
        insert:value => execute('insertText',value),
    };
}

export function inlineField(field,block,key,toolbar,onChange,select) {
    const doc = field.ownerDocument;
    const rich = key === 'text' && supportsRich(block);
    populate(field,block,key);
    field.contentEditable = rich ? 'true' : 'plaintext-only';
    field.setAttribute('role','textbox');
    field.setAttribute('aria-multiline','true');
    field.onfocus = () => {
        select();
        toolbar.activate(rich ? field : null,block);
    };
    field.onkeyup = field.onpointerup = field.onblur = toolbar.remember;
    field.ondrop = event => event.preventDefault();
    field.onpaste = event => {
        event.preventDefault();
        const html = rich && event.clipboardData.getData('text/html');
        if (html) doc.execCommand('insertHTML',false,cleanMessage(html,true).innerHTML);
        else doc.execCommand('insertText',false,event.clipboardData.getData('text/plain'));
    };
    field.onkeydown = event => {
        if (event.isComposing) return;
        if (event.key === 'Escape') field.blur();
        if (event.key === 'Enter' && rich) {
            event.preventDefault();
            doc.execCommand('insertLineBreak');
        }
    };
    field.oninput = () => {
        if (rich) {
            const clean = cleanMessage(field.innerHTML,true);
            const markup = clean.innerHTML;
            for (const br of clean.querySelectorAll('br')) br.replaceWith('\n');
            block.text = clean.textContent;
            if (clean.querySelector('*')) block.rich = markup;
            else delete block.rich;
        } else block[key] = field.innerText;
        onChange();
        toolbar.remember();
    };
}
