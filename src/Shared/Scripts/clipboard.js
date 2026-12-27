import { notify } from './toast.js';

/** Copy text with a fallback for browsers without the Clipboard API. */
export async function copyText(text, message) {
    try {
        await navigator.clipboard.writeText(text);
    } catch {
        const field = document.createElement('textarea');
        const focused = document.activeElement;
        field.value = text;
        field.readOnly = true;
        field.style.cssText = 'position:fixed;top:0;left:0;opacity:0';
        document.body.append(field);
        try {
            field.select();
            if (!document.execCommand('copy')) throw new Error('Copy failed.');
        } catch {
            notify('Clipboard unavailable.', true);
            return false;
        } finally {
            field.remove();
            if (focused instanceof HTMLElement) focused.focus({preventScroll:true});
        }
    }
    if (message) notify(message);
    return true;
}
