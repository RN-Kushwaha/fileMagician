/**
 * Keep an overlay rendered just long enough for its exit animation.
 * Reopening cancels that exit and leaves the new open state in control.
 */
const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');
const exits = new WeakMap();

/** Keep a right-click menu open through the pointer release, including in WebKit. */
export function dismissContextMenu(menu) {
    document.addEventListener('pointerdown', event => {
        if (!menu.contains(event.target)) menu.hidePopover();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') menu.hidePopover();
    });
}

export function cancelExit(element) {
    if (!element.hasAttribute('data-closing')) return;
    exits.delete(element);
    delete element.dataset.closing;
    element.style.removeProperty('--exit-opacity');
    element.style.removeProperty('--exit-start');
}

export function animateExit(element, finish) {
    if (reducedMotion.matches) {
        finish();
        return;
    }
    const style = getComputedStyle(element);
    element.style.setProperty('--exit-opacity', style.opacity);
    element.style.setProperty('--exit-start', style.translate);
    element.dataset.closing = '';
    const animation = element.getAnimations().find(item => item.animationName === 'overlay-out');
    if (!animation) {
        cancelExit(element);
        finish();
        return;
    }
    exits.set(element, animation);
    const complete = () => {
        if (exits.get(element) !== animation) return;
        cancelExit(element);
        finish();
    };
    animation.finished.then(complete, complete);
}

export function animatePopovers() {
    document.addEventListener('beforetoggle', event => {
        const popover = event.target;
        if (!popover.matches('[popover].menu')) return;
        if (event.newState === 'open') {
            cancelExit(popover);
            popover.inert = false;
        } else {
            animateExit(popover, () => { popover.inert = false; });
            // Let the browser complete its own focus restoration first.
            queueMicrotask(() => {
                if (exits.has(popover)) popover.inert = true;
            });
        }
    }, true);
}
