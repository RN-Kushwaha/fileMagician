/**
 * Slide longer tasks in from the right. Short decisions stay next to the
 * triggering control. Escape dismisses the current task and restores focus.
 */
import { createElement, X, Check, Trash2 } from 'lucide';
import { animateExit, cancelExit } from './overlay-motion.js';

const panels = [];
let pending;

export function hidePanel(panel) {
    const i = panels.findIndex(item => item.panel === panel);
    if (i < 0) return;
    const [{trigger}] = panels.splice(i, 1);
    panel.inert = true;
    panel.dispatchEvent(new Event('closing'));
    animateExit(panel, () => {
        panel.hidden = true;
        panel.dispatchEvent(new Event('close'));
    });
    panel.removeAttribute('open');
    if (panels.length) panels.at(-1).panel.inert = false;
    trigger?.focus({preventScroll:true});
}

export function showPanel(panel, trigger = document.activeElement) {
    if (panels.some(item => item.panel === panel)) return;
    cancelExit(panel);
    if (panels.length) panels.at(-1).panel.inert = true;
    panels.push({panel, trigger});
    panel.hidden = false;
    panel.inert = false;
    panel.setAttribute('open', '');
    panel.style.zIndex = String(40 + panels.length);
    panel.tabIndex = -1;
    panel.focus({preventScroll:true});
    if (panel.classList.contains('inlinePanel')) position(panel, trigger);
}

function position(panel, trigger, point) {
    const box = trigger?.getBoundingClientRect();
    const frame = trigger?.ownerDocument.defaultView?.frameElement;
    const frameBox = frame?.getBoundingClientRect();
    const offsetX = frameBox ? frameBox.left + frame.clientLeft : 0;
    const offsetY = frameBox ? frameBox.top + frame.clientTop : 0;
    const x = Number.isFinite(point?.x) ? point.x : box?.width ? box.left + offsetX : innerWidth - panel.offsetWidth - 16;
    let y = Number.isFinite(point?.y) ? point.y + 6 : box?.height ? box.bottom + offsetY + 6 : 72;
    if (!point && box?.height && panel.classList.contains('compactDecision') && y + panel.offsetHeight > innerHeight - 8) {
        y = box.top + offsetY - panel.offsetHeight - 6;
    }
    panel.style.left = Math.max(8, Math.min(x, innerWidth - panel.offsetWidth - 8)) + 'px';
    panel.style.top = Math.max(8, Math.min(y, innerHeight - panel.offsetHeight - 8)) + 'px';
}

export function confirmRemoval(action, trigger, point) {
    return decide('Are you sure?', action, trigger, point, true);
}

export function decide(message, action, trigger = document.activeElement, placement, compact = false) {
    pending?.(false);
    return new Promise(resolve => {
        const panel = document.createElement('section');
        panel.className = 'inlinePanel decision';
        panel.classList.toggle('compactDecision',compact);
        panel.setAttribute('aria-label', compact ? action + '. ' + message : message);
        const label = document.createElement('p');
        label.textContent = message;
        const cancel = document.createElement('button');
        const accept = document.createElement('button');
        for (const [control, text, icon] of [
            [cancel, 'Cancel', X],
            [accept, action, compact || /trash|delete|purge|discard/i.test(action) ? Trash2 : Check],
        ]) {
            control.type = 'button';
            control.title = text;
            control.setAttribute('aria-label', text);
            control.append(createElement(icon, {'aria-hidden':'true'}));
        }
        accept.className = compact || /trash|delete|purge|discard/i.test(action) ? 'danger' : 'primary';
        panel.append(label, cancel, accept);
        document.body.append(panel);
        let detach;
        const finish = value => {
            pending = undefined;
            detach?.();
            panel.inert = true;
            animateExit(panel, () => panel.remove());
            trigger?.focus({preventScroll:true});
            resolve(value);
        };
        pending = finish;
        cancel.onclick = () => finish(false);
        accept.onclick = () => finish(true);
        if (placement?.attach) detach = placement.attach(panel, trigger, cancel.onclick);
        else position(panel, trigger, placement);
        cancel.focus();
    });
}

document.addEventListener('pointerdown', event => {
    if (pending && event.target.closest('.decision')) return;
    pending?.(false);
    const top = panels.at(-1);
    if (top?.panel.classList.contains('inlinePanel') && !top.panel.contains(event.target)
        && !top.trigger?.contains(event.target)
        && top.panel.dispatchEvent(new Event('cancel', {cancelable:true}))) hidePanel(top.panel);
});
document.addEventListener('click', event => {
    const panel = event.target.closest('[data-close]')?.closest('.drawer,.inlinePanel');
    if (panel) hidePanel(panel);
});
window.addEventListener('resize', () => {
    for (const {panel, trigger} of panels) {
        if (panel.classList.contains('inlinePanel')) position(panel, trigger);
    }
});
document.addEventListener('keydown', event => {
    if (event.key !== 'Escape') return;
    if (document.querySelector(':popover-open')) return;
    if (pending) pending(false);
    else {
        const top = panels.at(-1)?.panel;
        if (!top || top.inert) return;
        if (top.dispatchEvent(new Event('cancel', {cancelable:true}))) hidePanel(top);
    }
    event.stopPropagation();
}, true);
