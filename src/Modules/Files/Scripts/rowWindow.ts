/** Keep keyed rows mounted across updates. Large collections only need the viewport
 * and a small buffer. Spacers participate in the existing list or grid layout. */
export function rowWindow<T>(
    container: HTMLElement, viewport: HTMLElement,
    key: (value: T) => string,
    create: (value: T) => HTMLElement,
    focusSelector: string,
    update?: (row: HTMLElement, value: T) => void,
) {
    let items: T[] = [], header: HTMLElement | undefined;
    let mounted = new Map<string, HTMLElement>();
    let columns = 1, stride = 0, gap = 0, offset = 0;
    let frame = 0, start = -1, end = -1;
    const threshold = 200;
    const before = spacer(), after = spacer();
    function spacer() {
        const element = document.createElement('div');
        element.setAttribute('aria-hidden', 'true');
        element.style.gridColumn = '1 / -1';
        return element;
    }

    function paint(force = false) {
        let first = 0, last = items.length;
        if (items.length > threshold) {
            const top = Math.max(0, viewport.scrollTop - offset);
            const height = viewport.clientHeight || 800;
            const row = Math.min(Math.floor(top / stride), Math.floor((items.length - 1) / columns));
            first = Math.max(0, row - 10) * columns;
            last = Math.min(items.length, (row + Math.ceil(height / stride) + 11) * columns);
        }
        if (!force && first === start && last === end) return;
        start = first;
        end = last;
        const next = new Map<string, HTMLElement>();
        const children: HTMLElement[] = header ? [header] : [];
        if (first) {
            before.style.height = (first / columns * stride - gap) + 'px';
            children.push(before);
        }
        for (let index = first; index < last; index++) {
            const value = items[index], id = key(value);
            const element = mounted.get(id) ?? create(value);
            if (force || !mounted.has(id)) update?.(element, value);
            next.set(id, element);
            children.push(element);
        }
        if (last < items.length) {
            after.style.height = (Math.ceil((items.length - last) / columns) * stride - gap) + 'px';
            children.push(after);
        }
        // Remove obsolete elements first so unchanged rows retain focus, drag and media state.
        const keep = new Set(children);
        for (const child of Array.from(container.children)) if (!keep.has(child as HTMLElement)) child.remove();
        let cursor = container.firstElementChild;
        for (const child of children) {
            if (child === cursor) cursor = cursor.nextElementSibling;
            else container.insertBefore(child, cursor);
        }
        mounted = next;
    }

    function measure() {
        if (items.length <= threshold || !container.clientWidth) return;
        const sample = mounted.values().next().value;
        if (!sample) return;
        const style = getComputedStyle(container);
        columns = style.display === 'grid' ? style.gridTemplateColumns.split(' ').length : 1;
        gap = parseFloat(style.rowGap) || 0;
        stride = sample.getBoundingClientRect().height + gap || stride;
        offset = container === viewport ? (header?.offsetHeight ?? 0)
            : container.getBoundingClientRect().top - viewport.getBoundingClientRect().top + viewport.scrollTop;
        paint(true);
    }
    // Native tab order handles adjacent controls. Jump keys must reach unmounted items too.
    function navigate(event: KeyboardEvent) {
        if (items.length <= threshold || event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
        if (!['Home', 'End', 'ArrowUp', 'ArrowDown'].includes(event.key)) return;
        const control = (event.target as Element).closest(focusSelector);
        if (!control) return;
        const current = [...mounted.values()].findIndex(row => row.contains(control));
        if (current < 0) return;
        const step = event.key === 'ArrowUp' ? -columns : columns;
        const index = event.key === 'Home' ? 0 : event.key === 'End' ? items.length - 1
            : Math.max(0, Math.min(items.length - 1, start + current + step));
        event.preventDefault();
        if (index < start || index >= end) {
            viewport.scrollTop = offset + Math.floor(index / columns) * stride;
            paint();
        }
        const row = mounted.get(key(items[index]));
        const target = row?.matches(focusSelector) ? row : row?.querySelector<HTMLElement>(focusSelector);
        target?.focus();
    }
    container.addEventListener('keydown', navigate);
    function scroll() {
        if (!frame && items.length > threshold) frame = requestAnimationFrame(() => {
            frame = 0;
            paint();
        });
    }
    viewport.addEventListener('scroll', scroll, {passive:true});
    const observer = new ResizeObserver(measure);
    observer.observe(viewport);
    return {
        invalidate(id: string) {
            mounted.delete(id);
        },
        render(values: T[], heading?: HTMLElement, reset = false, reveal = -1) {
            header = heading;
            const wasLarge = items.length > threshold;
            items = values;
            if (reset) mounted.clear();
            if (items.length > threshold && (!wasLarge || reset)) {
                stride = 28;
                columns = 1;
                gap = 0;
                paint(true);
                measure();
                if (reveal < 0) return;
            }
            if (reveal >= 0 && items.length > threshold) {
                const top = offset + Math.floor(reveal / columns) * stride;
                if (top < viewport.scrollTop || top + stride > viewport.scrollTop + viewport.clientHeight) {
                    viewport.scrollTop = Math.max(0, top - viewport.clientHeight / 2);
                }
            }
            paint(true);
        },
        measure,
        dispose() {
            observer.disconnect();
            container.removeEventListener('keydown', navigate);
            mounted.clear();
            items = [];
            viewport.removeEventListener('scroll', scroll);
            cancelAnimationFrame(frame);
        },
    };
}
