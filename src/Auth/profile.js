/** Provide hover access without taking focus from the current workspace control. */
import { byId } from '../Shared/js/api.js';

const button = byId('profileButton');
const menu = byId('profileMenu');

export function closeProfile() {
    if (menu.matches(':popover-open')) menu.hidePopover();
    return button;
}

export function startProfile() {
    let hoverOpened = false;
    let closeTimer;
    const stopClosing = () => clearTimeout(closeTimer);
    function closeWhenOutside() {
        stopClosing();
        closeTimer = setTimeout(() => {
            if (hoverOpened && !button.matches(':hover') && !menu.matches(':hover') &&
                !menu.contains(document.activeElement)) closeProfile();
        }, 170);
    }
    button.addEventListener('pointerenter', event => {
        stopClosing();
        if (event.pointerType !== 'mouse' || menu.matches(':popover-open')) return;
        hoverOpened = true;
        menu.showPopover({source:button});
    });
    button.addEventListener('pointerleave', closeWhenOutside);
    menu.addEventListener('pointerenter', stopClosing);
    menu.addEventListener('pointerleave', closeWhenOutside);
    menu.addEventListener('focusout', closeWhenOutside);
    button.addEventListener('click', event => {
        if (hoverOpened) {
            // Keep a hovered menu open when the avatar is explicitly activated.
            hoverOpened = false;
            event.preventDefault();
        } else if (event.detail === 0 && !menu.matches(':popover-open')) {
            event.preventDefault();
            menu.showPopover({source:button});
        } else return;
        if (event.detail === 0) menu.querySelector('#modeSwitch').focus({preventScroll:true});
    });
    menu.addEventListener('beforetoggle', event => {
        const open = event.newState === 'open';
        button.setAttribute('aria-expanded', String(open));
        if (!open) {
            hoverOpened = false;
            stopClosing();
            return;
        }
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
