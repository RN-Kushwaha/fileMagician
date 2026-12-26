export function startLayersResize(section, grip) {
    const layout = section.parentElement;
    const tabs = layout.querySelector('.inspectorTabs');
    const key = 'fileMagician.imageLayersHeight';
    let preferred;
    try { preferred = Number(localStorage.getItem(key)) || undefined; } catch {}

    function sizeLayers() {
        if (!layout.clientHeight) return;
        const remaining = layout.clientHeight - tabs.offsetHeight - grip.offsetHeight;
        const max = Math.max(0, remaining - Math.min(120, Math.round(layout.clientHeight * .3)));
        const min = Math.min(70, max);
        if (preferred !== undefined) {
            layout.style.setProperty('--layers-height', Math.max(min, Math.min(max, preferred)) + 'px');
        }
        grip.setAttribute('aria-valuemin', String(Math.min(min, section.offsetHeight)));
        grip.setAttribute('aria-valuemax', String(max));
        grip.setAttribute('aria-valuenow', String(section.offsetHeight));
    }
    const observer = new ResizeObserver(sizeLayers);
    observer.observe(layout);
    observer.observe(section);

    function rememberHeight() {
        preferred = section.offsetHeight;
        try { localStorage.setItem(key, String(preferred)); } catch {}
    }
    grip.onpointerdown = event => {
        if (event.button !== 0) return;
        event.preventDefault();
        grip.focus({preventScroll:true});
        const start = event.clientY;
        const height = section.offsetHeight;
        grip.setPointerCapture(event.pointerId);
        grip.onpointermove = move => {
            preferred = Math.round(height + move.clientY - start);
            sizeLayers();
        };
        grip.onlostpointercapture = () => {
            grip.onpointermove = null;
            if (preferred !== undefined) rememberHeight();
        };
    };
    grip.onkeydown = event => {
        if (event.altKey || event.ctrlKey || event.metaKey) return;
        const height = section.offsetHeight;
        const positions = {Home:0, End:layout.clientHeight, ArrowUp:height - 16, ArrowDown:height + 16};
        if (!Object.hasOwn(positions, event.key)) return;
        event.preventDefault();
        preferred = positions[event.key];
        sizeLayers();
        rememberHeight();
    };
}
