/** Stack notifications and give each card its own pausable countdown. */
import { CircleAlert, CircleCheck, createElement, Info, X } from 'lucide';
import { animateExit } from './overlay-motion.js';

const modes = {
    success: {icon:CircleCheck, duration:6500},
    info: {icon:Info, duration:8000},
    warning: {icon:CircleAlert, duration:11000},
};
const stack = document.getElementById('msg');
const template = document.getElementById('toastTemplate');
const status = document.getElementById('toastStatus');
const alert = document.getElementById('toastAlert');
const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');

export function notify(message, tone = 'success') {
    if (!stack) return;
    const kind = tone === true ? 'warning' : tone === false ? 'success' : tone;
    const {icon, duration} = modes[kind];
    const card = template.content.firstElementChild.cloneNode(true);
    const close = card.querySelector('.dismissToast');
    const bar = card.querySelector('.toastTrack > span');
    const announcement = document.createElement('span');
    card.dataset.tone = kind;
    card.querySelector('.toastIcon').append(createElement(icon));
    card.querySelector('.toastMessage').textContent = message;
    close.append(createElement(X, {'aria-hidden':'true'}));
    announcement.textContent = message;
    (kind === 'warning' ? alert : status).append(announcement);

    let remaining = duration, deadline, frame, returnFocus;
    function paint() {
        const fraction = remaining / duration;
        bar.style.transform = 'scaleX(' + (reducedMotion.matches ? Math.ceil(fraction * 20) / 20 : fraction) + ')';
    }
    function dismiss() {
        if (remaining === undefined) return;
        pause();
        remaining = undefined;
        document.removeEventListener('visibilitychange', syncVisibility);
        if (card.contains(document.activeElement) && returnFocus?.isConnected) {
            returnFocus.focus({preventScroll:true});
        }
        card.inert = true;
        animateExit(card, () => {
            card.remove();
            announcement.remove();
            stack.hidden = !stack.childElementCount;
        });
    }
    function pause() {
        if (frame === undefined) return;
        cancelAnimationFrame(frame);
        frame = undefined;
        remaining = Math.max(0, deadline - performance.now());
        paint();
    }
    function tick() {
        frame = undefined;
        remaining = Math.max(0, deadline - performance.now());
        paint();
        if (remaining) frame = requestAnimationFrame(tick);
        else dismiss();
    }
    function resume() {
        if (remaining === undefined || frame !== undefined || document.hidden || card.matches(':hover, :focus-within')) return;
        deadline = performance.now() + remaining;
        frame = requestAnimationFrame(tick);
    }
    function syncVisibility() {
        if (document.hidden) pause();
        else resume();
    }
    close.onclick = dismiss;
    card.addEventListener('pointerenter', pause);
    card.addEventListener('pointerleave', resume);
    card.addEventListener('focusin', event => {
        if (!card.contains(event.relatedTarget)) returnFocus = event.relatedTarget;
        pause();
    });
    card.addEventListener('focusout', () => queueMicrotask(resume));
    document.addEventListener('visibilitychange', syncVisibility);

    stack.append(card);
    stack.hidden = false;
    stack.scrollTop = stack.scrollHeight;
    resume();
}

export function fail(error) {
    notify(error.message || 'Operation failed.', 'warning');
}
