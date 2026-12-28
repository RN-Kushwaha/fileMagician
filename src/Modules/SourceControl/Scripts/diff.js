import { diffPages, lineDiff } from './diffModel.js';
import workerUrl from 'virtual:entry-url/diff-worker';

export { lineDiff, diffPages };

export function backgroundDiff(before, after) {
    return before.length + after.length >= 131072 && typeof Worker !== 'undefined';
}

// Serialize large jobs so a multi-file review never starts one worker per file.
let queue = Promise.resolve(), worker, idle;
function stopWorker() {
    worker?.terminate();
    worker = null;
}
// Start fetching the worker while the requested revision is still in flight.
export function warmDiff() {
    if (worker || typeof Worker === 'undefined') return;
    try {
        worker = new Worker(workerUrl, {type:'module'});
        worker.onerror = stopWorker;
        idle = setTimeout(stopWorker, 15000);
    } catch { stopWorker(); }
}

export function compareLarge(before, after, paginate, current) {
    const job = queue.then(async () => {
        if (!current()) return;
        clearTimeout(idle);
        let timeout;
        try {
            worker ??= new Worker(workerUrl, {type:'module'});
            const result = await new Promise((resolve, reject) => {
                timeout = setTimeout(reject, 12000);
                worker.onerror = worker.onmessageerror = reject;
                worker.onmessage = event => resolve(event.data);
                // Skip duplicate leading blocks. Bound main-thread work even on huge drafts.
                const end = Math.min(before.length, after.length, 4194304);
                let prefix = 0;
                const budget = performance.now() + 1;
                while (prefix + 16384 <= end && performance.now() < budget
                    && before.slice(prefix, prefix + 16384) === after.slice(prefix, prefix + 16384)) {
                    prefix += 16384;
                }
                worker.postMessage({before, after:after.slice(prefix), prefix, paginate});
            });
            if (!current()) return;
            // The worker returns offsets. Reuse the editor's strings instead of copying them back.
            const ranges = paginate ? result.ranges : result;
            for (const part of ranges) {
                const source = part.type === '+' ? after : before;
                part.text = source.slice(part.start, part.end);
            }
            if (paginate) for (const page of result.pages) {
                for (const part of page) part.text = ranges[part.group].text;
            }
            return result;
        } catch {
            stopWorker();
            if (!current()) return;
            const groups = lineDiff(before, after);
            return paginate ? diffPages(groups) : groups;
        } finally {
            clearTimeout(timeout);
            if (worker) {
                worker.onerror = worker.onmessageerror = worker.onmessage = null;
                idle = setTimeout(stopWorker, 15000);
            }
        }
    });
    queue = job.then(() => {}, () => {});
    return job;
}

export function renderDiff(container, before, after) {
    if (backgroundDiff(before, after)) {
        const pending = document.createElement('span');
        pending.setAttribute('role','status');
        pending.textContent = 'Comparing…';
        container.append(pending);
        compareLarge(before, after, true, () => pending.parentNode === container).then(result => {
            if (!result || pending.parentNode !== container) return;
            const fragment = document.createDocumentFragment();
            displayPages(fragment, result);
            pending.replaceWith(fragment);
        });
    } else displayPages(container, diffPages(lineDiff(before, after)));
}

function displayPages(container, {pages, firstChange}) {
    if (!pages.length) {
        container.append(Object.assign(document.createElement('p'), {textContent:'Empty file.'}));
        return;
    }
    const pre = document.createElement('pre');
    const previous = document.createElement('button'), next = document.createElement('button');
    previous.type = next.type = 'button';
    const position = document.createElement('span');
    let page = firstChange;
    function render() {
        pre.replaceChildren();
        for (const {type, text, start, end} of pages[page]) {
            const span = document.createElement('span');
            span.className = type === '+' ? 'added' : type === '-' ? 'removed' : '';
            const prefix = type + ' ';
            const lineStart = start === 0 || text[start - 1] === '\n';
            span.textContent = (lineStart ? prefix : '') + text.slice(start, end).replace(/\n(?!$)/g, '\n' + prefix);
            if (end === text.length && !text.endsWith('\n')) span.textContent += '\n\\ No newline at end of file\n';
            pre.append(span);
        }
        previous.disabled = page === 0;
        next.disabled = page === pages.length - 1;
        position.textContent = 'Page ' + (page + 1) + ' of ' + pages.length;
    }
    if (pages.length > 1) {
        const nav = document.createElement('nav');
        nav.setAttribute('aria-label', 'Diff pages');
        previous.textContent = 'Previous';
        next.textContent = 'Next';
        previous.onclick = () => { page--; render(); };
        next.onclick = () => { page++; render(); };
        nav.append(previous, position, next);
        container.append(nav);
    }
    container.append(pre);
    render();
}
