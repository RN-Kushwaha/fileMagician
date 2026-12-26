/** Bind the studio's left and right panels, which share the canvas on narrow screens. */
export function startEditorSidebars(mobile, left, right, initiallyOpen, onHideLeft) {
    function setSidebar(sidebar, toggle, visible) {
        if (sidebar === left.panel && !visible) onHideLeft?.();
        sidebar.hidden = !visible;
        toggle.setAttribute('aria-expanded', String(visible));
    }

    for (const [current, other] of [[left, right], [right, left]]) {
        const {panel, toggle, close} = current;
        toggle.onclick = () => {
            const opening = panel.hidden;
            if (opening && mobile.matches) setSidebar(other.panel, other.toggle, false);
            setSidebar(panel, toggle, opening);
        };
        close.onclick = () => {
            setSidebar(panel, toggle, false);
            toggle.focus();
        };
    }

    function reset() {
        const visible = !mobile.matches && initiallyOpen();
        for (const {panel, toggle} of [left, right]) setSidebar(panel, toggle, visible);
    }
    mobile.addEventListener('change', reset);
    reset();
    return setSidebar;
}
