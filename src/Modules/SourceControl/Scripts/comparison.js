import { createElement, Columns2, Rows2, Pencil, ArrowLeft, ArrowRight, Check, ChevronLeft, ChevronRight } from 'lucide';
import { drawSplit } from './split.js';
import { applyComparisonToEditor } from '../../Editor/Scripts/editor.js';
import { fail, notify } from '../../../Shared/Scripts/api.js';

// Changes are drafts until explicitly sent to the normal editor; checkpoints stay immutable.
export function comparisonView(pane, {path, original, compared, data, workspace, initialLine, onPosition}) {
    let before = data.previous, after = data.current, editing = false;
    const initialBefore = before, initialAfter = after;
    const toolbar = document.createElement('header');
    toolbar.className = 'comparisonToolbar toolbarControls';
    const title = document.createElement('strong');
    title.textContent = path;
    title.title = path + ' · ' + original + ' → ' + compared;
    const labels = document.createElement('span');
    labels.className = 'comparisonLabels';
    labels.textContent = original + ' → ' + compared;
    const button = (label, icon, action) => {
        const result = document.createElement('button');
        result.type = 'button'; result.title = label; result.setAttribute('aria-label', label);
        result.append(createElement(icon, {'aria-hidden':'true'})); result.onclick = action;
        return result;
    };
    const panes = document.createElement('div'); panes.className = 'comparisonPanes';
    const leftPane = document.createElement('section'), rightPane = document.createElement('section');
    const leftHeading = document.createElement('div'), rightHeading = document.createElement('div');
    leftHeading.className = rightHeading.className = 'comparisonHeading';
    leftHeading.textContent = original; rightHeading.textContent = compared;
    const left = document.createElement('div'), right = document.createElement('div');
    left.className = right.className = 'comparisonLines';
    const leftInput = document.createElement('textarea'), rightInput = document.createElement('textarea');
    leftInput.setAttribute('aria-label', 'Edit left comparison draft');
    rightInput.setAttribute('aria-label', 'Edit right comparison draft');
    leftInput.spellcheck = rightInput.spellcheck = false;
    leftInput.hidden = rightInput.hidden = true;
    leftPane.append(leftHeading, left, leftInput); rightPane.append(rightHeading, right, rightInput);
    panes.append(leftPane, rightPane);
    const status = document.createElement('span'); status.className = 'comparisonPosition';
    const previous = document.createElement('button'), next = document.createElement('button');
    const layout = button('Stack comparison vertically', Rows2, () => {
        const stacked = panes.classList.toggle('stacked');
        layout.title = stacked ? 'Show side by side' : 'Stack comparison vertically';
        layout.setAttribute('aria-label', layout.title);
        layout.replaceChildren(createElement(stacked ? Columns2 : Rows2, {'aria-hidden':'true'}));
    });
    const dirty = () => {
        const changed = before !== initialBefore || after !== initialAfter;
        pane.dataset.dirty = String(changed);
        pane._comparisonTab?.classList.toggle('unsaved', changed);
    };
    let firstRender = true;
    const showDraft = () => {
        left.hidden = right.hidden = editing;
        leftInput.hidden = rightInput.hidden = !editing;
        status.hidden = editing;
        if (editing) { leftInput.value = before; rightInput.value = after; }
        else drawSplit(before, after, {left, right, previous, next, status, rowHeight:20, initialRow:firstRender ? initialLine : Math.floor(left.scrollTop / 20), transfer:(block, direction) => {
            if (direction === 'right') after = after.slice(0, block.freshStart) + block.old + after.slice(block.freshStart + block.fresh.length);
            else before = before.slice(0, block.oldStart) + block.fresh + before.slice(block.oldStart + block.old.length);
            dirty(); showDraft();
        }});
        firstRender = false;
        edit.setAttribute('aria-pressed', String(editing));
    };
    const edit = button('Edit comparison drafts', Pencil, () => { editing = !editing; showDraft(); });
    const toRight = button('Copy entire left draft to right', ArrowRight, () => {
        after = before; dirty(); showDraft();
    });
    const toLeft = button('Copy entire right draft to left', ArrowLeft, () => {
        before = after; dirty(); showDraft();
    });
    const apply = button('Apply right draft to editor', Check, async () => {
        try {
            if (await applyComparisonToEditor(path, after)) notify('Comparison draft opened in the editor. Save the file to apply it.');
        } catch (error) { fail(error); }
    });
    apply.hidden = !workspace;
    leftInput.oninput = () => { before = leftInput.value; dirty(); };
    rightInput.oninput = () => { after = rightInput.value; dirty(); };
    toolbar.append(title, labels, status, layout, edit, toLeft, toRight, apply);
    pane.replaceChildren(toolbar, panes);
    left.onscroll = () => { if (right.scrollTop !== left.scrollTop) right.scrollTop = left.scrollTop; onPosition?.(Math.floor(left.scrollTop / 20)); };
    right.onscroll = () => { if (left.scrollTop !== right.scrollTop) left.scrollTop = right.scrollTop; };
    showDraft();
    return toolbar;
}
