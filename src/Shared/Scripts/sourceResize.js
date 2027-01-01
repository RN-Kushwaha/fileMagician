export function mountSourceResize(grip,pane,container,variable,initial,limits) {
    const key = 'fileMagician.' + grip.id;
    let sizes = {};
    try { sizes = JSON.parse(localStorage.getItem(key)) ?? {}; } catch {}
    // Follow the actual split, including changes driven by a container query.
    const vertical = () => getComputedStyle(container).flexDirection === 'column';
    const dimension = () => vertical() ? 'height' : 'width';
    function resize(value) {
        if (grip.hidden || !pane.getClientRects().length) return;
        const available = container.getBoundingClientRect()[dimension()] - 8;
        const [minimum,remaining] = limits;
        const min = Math.round(Math.min(minimum,available * .4));
        const max = Math.round(Math.max(min,available - Math.min(remaining,available * .4)));
        const next = Math.round(Math.max(min,Math.min(value,max)));
        pane.style.setProperty(variable,next + 'px');
        grip.setAttribute('aria-orientation',vertical() ? 'horizontal' : 'vertical');
        grip.setAttribute('aria-valuemin',String(min));
        grip.setAttribute('aria-valuemax',String(max));
        grip.setAttribute('aria-valuenow',String(next));
        return next;
    }
    function refresh() {
        resize(sizes[dimension()] ?? container.getBoundingClientRect()[dimension()] * initial);
    }
    function save(value) {
        if (value === undefined) return;
        sizes[dimension()] = value;
        try { localStorage.setItem(key,JSON.stringify(sizes)); } catch {}
    }
    grip.onpointerdown = event => {
        if (!event.isPrimary || event.button !== 0) return;
        event.preventDefault();
        grip.focus({preventScroll:true});
        const axis = vertical() ? 'clientY' : 'clientX';
        const direction = !vertical() && getComputedStyle(container).direction === 'rtl' ? -1 : 1;
        const start = event[axis];
        const width = pane.getBoundingClientRect()[dimension()];
        grip.setPointerCapture(event.pointerId);
        container.dataset.resizingSource = '';
        grip.onpointermove = move => resize(width + direction * (move[axis] - start));
        grip.onlostpointercapture = () => {
            grip.onpointermove = null;
            delete container.dataset.resizingSource;
            save(pane.getBoundingClientRect()[dimension()]);
        };
    };
    grip.onkeydown = event => {
        const arrows = vertical() ? ['ArrowUp','ArrowDown'] : ['ArrowLeft','ArrowRight'];
        if (![...arrows,'Home','End'].includes(event.key)) return;
        event.preventDefault();
        const direction = !vertical() && getComputedStyle(container).direction === 'rtl' ? -1 : 1;
        const current = pane.getBoundingClientRect()[dimension()];
        save(resize(event.key === 'Home' ? 0 : event.key === 'End' ? Infinity
            : current + direction * (event.key === arrows[0] ? -20 : 20)));
    };
    new ResizeObserver(refresh).observe(container);
    return refresh;
}
