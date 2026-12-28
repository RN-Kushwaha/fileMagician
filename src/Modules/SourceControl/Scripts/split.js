// Match replacements by row and leave a gap opposite an insertion or deletion.
// Keep row offsets for virtual rendering, even for files with hundreds of thousands of lines.
import { byId } from '../../../Shared/Scripts/api.js';
import { showPanel } from '../../../Shared/Scripts/panels.js';
import { backgroundDiff, compareLarge, lineDiff } from './diff.js';

const panel = byId('splitDiff');
const grip = byId('diffGrip');
const panes = byId('diffPanes');
const left = byId('diffLeft'), right = byId('diffRight');
const previous = byId('diffPrevious'), next = byId('diffNext');
const target = byId('diffTarget');

function resize(value) {
    const percent = Math.round(Math.min(80, Math.max(20, value)));
    panes.style.setProperty('--split', percent + '%');
    grip.setAttribute('aria-valuenow', String(percent));
}
grip.onpointerdown = event => {
    if (event.button === 0) grip.setPointerCapture(event.pointerId);
};
grip.onpointermove = event => {
    if (!grip.hasPointerCapture(event.pointerId)) return;
    const box = panes.getBoundingClientRect();
    resize(100 * (event.clientX - box.left) / box.width);
};
grip.ondblclick = () => resize(50);
grip.onkeydown = event => {
    if (!['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
    event.preventDefault();
    const current = Number(grip.getAttribute('aria-valuenow'));
    resize(event.key === 'Home' ? 20 : event.key === 'End' ? 80 : current + (event.key === 'ArrowRight' ? 5 : -5));
};
for (const [side, peer] of [[left,right],[right,left]]) {
    side.onscroll = () => {
        if (peer.scrollTop !== side.scrollTop) peer.scrollTop = side.scrollTop;
    };
}

function pairedBlocks(groups) {
    const blocks = [];
    for (let i = 0; i < groups.length; i++) {
        const {type,text} = groups[i];
        if (type === ' ') blocks.push({old:text, fresh:text, common:true});
        else if (type === '+') blocks.push({old:'', fresh:text});
        else {
            const fresh = groups[i+1]?.type === '+' ? groups[++i].text : '';
            blocks.push({old:text, fresh});
        }
    }
    let oldStart = 0, freshStart = 0;
    for (const block of blocks) {
        block.oldStart = oldStart; block.freshStart = freshStart;
        oldStart += block.old.length; freshStart += block.fresh.length;
    }
    return blocks;
}

function lineEnd(text, offset) {
    if (offset >= text.length) return offset;
    const end = text.indexOf('\n', offset);
    return end < 0 ? text.length : end + 1;
}

function walk(blocks, state, visit, beginPage) {
    let count = 0, chars = 0;
    for (; state.index < blocks.length; state.index++) {
        const block = blocks[state.index];
        while (state.a < block.old.length || state.b < block.fresh.length) {
            const a = lineEnd(block.old,state.a), b = lineEnd(block.fresh,state.b);
            const length = a - state.a + b - state.b;
            if (count && (count === 400 || chars + length > 131072)) {
                if (!beginPage) return;
                beginPage({...state});
                count = chars = 0;
            }
            if (visit) visit(block, state, a, b);
            if (a > state.a) state.left++;
            if (b > state.b) state.right++;
            state.a = a;
            state.b = b;
            state.row++;
            count++;
            chars += length;
        }
        state.a = state.b = 0;
    }
}

function addLine(side, text, number, kind) {
    const row = document.createElement('div');
    row.className = text ? kind : 'gap';
    if (text) {
        const gutter = document.createElement('span');
        gutter.textContent = number;
        row.append(gutter, text.replace(/\r?\n$/, ''));
        if (!text.endsWith('\n')) {
            const marker = document.createElement('small');
            marker.textContent = '  No newline at end of file';
            row.append(marker);
        }
    }
    side.append(row);
    return row;
}

const renderedDiffs = new WeakMap();
export async function drawSplit(before, after, controls = {}) {
    const left = controls.left || byId('diffLeft'), right = controls.right || byId('diffRight');
    const previous = controls.previous || byId('diffPrevious'), next = controls.next || byId('diffNext');
    const status = controls.status || byId('diffPosition');
    renderedDiffs.get(left)?.();
    left.replaceChildren(); right.replaceChildren();
    previous.hidden = next.hidden = true;
    previous.onclick = next.onclick = null;
    const bytes = new TextEncoder();
    if ([before,after].some(text => text.length > 1048576 || bytes.encode(text).length > 1048576)) {
        status.textContent = 'Text preview limit is 1 MiB per version.';
        return;
    }
    let groups;
    if (backgroundDiff(before, after)) {
        const cancel = () => renderedDiffs.delete(left);
        renderedDiffs.set(left, cancel);
        status.textContent = 'Comparing…';
        groups = await compareLarge(before, after, false, () => renderedDiffs.get(left) === cancel);
        if (!groups || renderedDiffs.get(left) !== cancel) return;
    } else groups = lineDiff(before,after);
    const blocks = pairedBlocks(groups);
    const start = {index:0, a:0, b:0, left:1, right:1, row:0};
    const checkpoints = [{...start}], end = {...start};
    walk(blocks, end, null, state => checkpoints.push(state));
    const first = blocks.findIndex(block => !block.common);
    status.textContent = (first < 0 ? 'Identical text · ' : '') + end.row.toLocaleString() + ' lines';
    const rowHeight = controls.rowHeight || 21;
    let frame = 0, firstPage = -1, lastPage = -1;
    function spacer(side, height) {
        if (!height) return;
        const node = document.createElement('div');
        node.className = 'diffSpacer'; node.style.height = height + 'px';
        node.setAttribute('aria-hidden', 'true'); side.append(node);
    }
    function render() {
        frame = 0;
        const scrollTop = Math.max(left.scrollTop, right.scrollTop);
        const visibleRows = Math.ceil(Math.max(left.clientHeight, right.clientHeight, 400) / rowHeight);
        const firstRow = Math.max(0, Math.floor(scrollTop / rowHeight) - 100);
        const lastRow = Math.min(end.row, firstRow + visibleRows + 200);
        let begin = checkpoints.findLastIndex(point => point.row <= firstRow);
        if (begin < 0) begin = 0;
        let finish = checkpoints.findLastIndex(point => point.row <= lastRow);
        if (finish < begin) finish = begin;
        if (begin === firstPage && finish === lastPage) return;
        firstPage = begin; lastPage = finish;
        const top = checkpoints[begin].row * rowHeight;
        const bottom = (end.row - (checkpoints[finish + 1]?.row ?? end.row)) * rowHeight;
        const oldTop = left.scrollTop, newTop = right.scrollTop;
        left.replaceChildren(); right.replaceChildren();
        spacer(left, top); spacer(right, top);
        for (let page = begin; page <= finish; page++) walk(blocks, {...checkpoints[page]}, (block, state, a, b) => {
            const oldRow = addLine(left, block.old.slice(state.a,a), state.left, block.common ? '' : 'removed');
            const newRow = addLine(right, block.fresh.slice(state.b,b), state.right, block.common ? '' : 'added');
            if (controls.transfer && !block.common && state.a === 0 && state.b === 0) {
                for (const [row, direction, symbol] of [[oldRow, 'right', '→'], [newRow, 'left', '←']]) {
                    const button = document.createElement('button');
                    button.type = 'button'; button.className = 'diffTransfer'; button.textContent = symbol;
                    button.title = button.ariaLabel = 'Copy change ' + (direction === 'right' ? 'left to right' : 'right to left');
                    button.onclick = () => controls.transfer(block, direction);
                    row.prepend(button);
                }
            }
        });
        spacer(left, bottom); spacer(right, bottom);
        left.scrollTop = oldTop; right.scrollTop = newTop;
    }
    const schedule = () => { if (!frame) frame = requestAnimationFrame(render); };
    left.addEventListener('scroll', schedule); right.addEventListener('scroll', schedule);
    const cleanup = () => {
        left.removeEventListener('scroll', schedule); right.removeEventListener('scroll', schedule);
        if (frame) cancelAnimationFrame(frame);
    };
    renderedDiffs.set(left, cleanup);
    const changePage = first < 0 ? 0 : Math.max(0, checkpoints.findLastIndex(point => point.index < first || (point.index === first && !point.a && !point.b)));
    const initialTop = controls.initialRow == null ? Math.max(0, checkpoints[changePage].row * rowHeight - 80) : Math.max(0, Math.min(end.row, controls.initialRow) * rowHeight);
    render();
    requestAnimationFrame(() => {
        if (!left.isConnected || renderedDiffs.get(left) !== cleanup) return;
        left.scrollTop = right.scrollTop = initialTop;
        schedule();
    });
}

export function showDiff(title, label, content, choices, trigger, compareToEditor = false) {
    byId('diffTitle').textContent = title;
    byId('diffOriginal').textContent = label;
    target.replaceChildren(...choices.map(({name}, index) => new Option(name, String(index))));
    target.disabled = choices.length === 1;
    panes.classList.toggle('compareEditor', compareToEditor);
    target.onchange = () => {
        const selected = choices[target.selectedIndex].text;
        if (compareToEditor) drawSplit(selected, content);
        else drawSplit(content, selected);
    };
    showPanel(panel, trigger);
    target.onchange();
}

panel.addEventListener('close', () => {
    renderedDiffs.get(left)?.();
    renderedDiffs.delete(left);
    target.onchange = previous.onclick = next.onclick = null;
    target.replaceChildren();
    left.replaceChildren();
    right.replaceChildren();
});
