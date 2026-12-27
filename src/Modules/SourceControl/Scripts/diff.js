// Keep long identical regions as slices of the input. Only split the changed
// region into individual lines if its alignment fits the comparison budget.
function lineCount(text) {
    let lines = text.length && !text.endsWith('\n') ? 1 : 0;
    for (let i = text.indexOf('\n'); i >= 0; i = text.indexOf('\n', i + 1)) lines++;
    return lines;
}

export function lineDiff(before, after) {
    if (before === after) return before ? [{type:' ', text:before}] : [];
    const groups = [];
    function append(type, text) {
        if (!text) return;
        const last = groups.at(-1);
        if (last?.type === type) last.text += text;
        else groups.push({type, text});
    }
    let prefix = 0;
    while (prefix < Math.min(before.length, after.length) && before.charCodeAt(prefix) === after.charCodeAt(prefix)) prefix++;
    const start = prefix ? before.lastIndexOf('\n', prefix - 1) + 1 : 0;
    let leftEnd = before.length, rightEnd = after.length;
    while (leftEnd > start && rightEnd > start && before.charCodeAt(leftEnd - 1) === after.charCodeAt(rightEnd - 1)) {
        leftEnd--;
        rightEnd--;
    }
    // A shared suffix can start midway through different lines.
    if ((leftEnd > 0 && before[leftEnd - 1] !== '\n') || (rightEnd > 0 && after[rightEnd - 1] !== '\n')) {
        const newline = before.indexOf('\n', leftEnd);
        const skip = (newline < 0 ? before.length : newline + 1) - leftEnd;
        leftEnd += skip;
        rightEnd += skip;
    }

    append(' ', before.slice(0, start));
    const oldText = before.slice(start, leftEnd), newText = after.slice(start, rightEnd);
    const height = lineCount(oldText), width = lineCount(newText);
    if (height && width && (height + 1) * (width + 1) <= 1000000 && Math.max(height, width) <= 20000) {
        const split = text => text.match(/[^\n]*\n|[^\n]+$/g);
        const left = split(oldText), right = split(newText);
        const stride = width + 1;
        const lengths = new Uint32Array((height + 1) * stride);
        for (let i = height - 1; i >= 0; i--) {
            for (let j = width - 1; j >= 0; j--) {
                const k = i * stride + j;
                lengths[k] = left[i] === right[j] ? lengths[k+stride+1] + 1
                    : Math.max(lengths[k+stride], lengths[k+1]);
            }
        }
        let i = 0, j = 0;
        while (i < height || j < width) {
            const k = i * stride + j;
            if (i < height && j < width && left[i] === right[j]) {
                append(' ', left[i++]);
                j++;
            } else if (j === width || (i < height && lengths[k+stride] >= lengths[k+1])) {
                append('-', left[i++]);
            } else append('+', right[j++]);
        }
    } else {
        append('-', oldText);
        append('+', newText);
    }
    append(' ', before.slice(leftEnd));
    return groups;
}

// Bound both line count and text length on screen, including minified files
// with a single very long line. Keep offsets so pages can be opened directly.
export function diffPages(groups) {
    const pages = [];
    let firstChange = -1, chars = 0, lines = 0;
    for (const {type, text} of groups) {
        let offset = 0;
        let newline = text.indexOf('\n');
        while (offset < text.length) {
            if (!chars) pages.push([]);
            const start = offset;
            let limit = Math.min(text.length, offset + 65536 - chars);
            // Keep UTF-16 surrogate pairs together when splitting a long line.
            if (limit < text.length && text.charCodeAt(limit) >= 0xdc00 && text.charCodeAt(limit) <= 0xdfff) {
                if (limit - offset === 1) { chars = lines = 0; continue; }
                limit--;
            }
            while (newline >= 0 && newline < limit) {
                const end = newline + 1;
                newline = text.indexOf('\n', end);
                if (++lines === 400) { limit = end; break; }
            }
            offset = limit;
            if (type !== ' ' && firstChange < 0) firstChange = pages.length - 1;
            pages.at(-1).push({type, text, start, end:offset});
            chars += offset - start;
            if (chars >= 65536 || lines >= 400) chars = lines = 0;
        }
    }
    return {pages, firstChange:Math.max(firstChange, 0)};
}

export function renderDiff(container, before, after) {
    const {pages, firstChange} = diffPages(lineDiff(before, after));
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
