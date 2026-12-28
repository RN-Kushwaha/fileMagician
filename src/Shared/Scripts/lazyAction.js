import { fail } from './toast.js';

/** Load and bind the tool on first use, sharing rapid clicks and allowing a retry on failure. */
export function lazyAction(id, prepare) {
    const trigger = document.getElementById(id);
    if (!trigger) return;
    trigger.onclick = async () => {
        if (trigger.hasAttribute('aria-busy')) return;
        trigger.setAttribute('aria-busy', 'true');
        try {
            const open = await prepare();
            trigger.onclick = open;
            open();
        } catch (error) {
            fail(error);
        } finally {
            trigger.removeAttribute('aria-busy');
        }
    };
}
