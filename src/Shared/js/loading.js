/**
 * Fill a list with accessible placeholders. A superseded request can clean up
 * its own loading state without touching the next request's skeleton.
 */
const active = new WeakMap();

export function showSkeleton(target, label, count = 4) {
    const table = target.tagName === 'TBODY';
    const rows = Array.from({length: count}, (_, index) => {
        const row = document.createElement(table ? 'tr' : 'div');
        const cell = table ? row.insertCell() : row;
        if (table) cell.colSpan = 5;
        row.className = 'skeletonRow';
        const shape = document.createElement('span');
        shape.className = 'skeletonShape';
        shape.setAttribute('aria-hidden', 'true');
        shape.append(document.createElement('span'), document.createElement('span'));
        cell.append(shape);
        if (!index) {
            const status = document.createElement('span');
            status.className = 'visuallyHidden';
            status.textContent = label;
            cell.append(status);
        } else {
            row.setAttribute('aria-hidden', 'true');
        }
        return row;
    });
    active.set(target, rows);
    target.setAttribute('aria-busy', 'true');
    target.replaceChildren(...rows);
    return () => {
        if (active.get(target) !== rows) return;
        rows.forEach(row => row.remove());
        active.delete(target);
        target.removeAttribute('aria-busy');
    };
}
