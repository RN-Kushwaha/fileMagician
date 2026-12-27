/** Position the profile popover and support keyboard navigation. */
import { byId } from '../../../Shared/Scripts/api.js';

const button = byId('profileButton');
const menu = byId('profileMenu');

export function closeProfile() {
    if (menu.matches(':popover-open')) menu.hidePopover();
    return button;
}

export function startProfile() {
    button.addEventListener('click', event => {
        if (event.detail !== 0 || menu.matches(':popover-open')) return;
        event.preventDefault();
        menu.showPopover({source:button});
        menu.querySelector('#modeSwitch').focus({preventScroll:true});
    });
    menu.addEventListener('beforetoggle', event => {
        const open = event.newState === 'open';
        button.setAttribute('aria-expanded', String(open));
        if (!open) return;
        const anchor = button.getBoundingClientRect();
        menu.style.top = anchor.bottom + 8 + 'px';
        menu.style.right = Math.max(8, innerWidth - anchor.right) + 'px';
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || !menu.matches(':popover-open')) return;
        event.preventDefault();
        closeProfile().focus({preventScroll:true});
    }, true);
    menu.addEventListener('keydown', event => {
        if (!['ArrowDown','ArrowUp','Home','End'].includes(event.key)) return;
        event.preventDefault();
        const controls = [...menu.querySelectorAll('button:not(:disabled), a[href]')]
            .filter(control => control.getClientRects().length);
        const index = controls.indexOf(document.activeElement);
        const target = event.key === 'Home' ? 0 : event.key === 'End' ? controls.length - 1
            : (index + (event.key === 'ArrowDown' ? 1 : -1) + controls.length) % controls.length;
        controls[target]?.focus();
    });
}
