import { loadAce } from '../../../Editor/Scripts/aceLoader.js';
import { byId } from '../../../../Shared/Scripts/api.js';
import { decide } from '../../../../Shared/Scripts/panels.js';
import { mountProjectSource } from './projectSource.js';
import { mountSourceResize } from './sourceResize.js';
import { blockContent } from '../layouts/layout.js';
import { cleanSource, sourceLimit } from './sourceHtml.js';
import { layoutFileSource, writeLayoutFile } from '../export/projectFiles.js';

export function mountSourceEditor({selectedBlock, preferBlock, label, remember, changed, opened, site, currentPage, selectPage}) {
    const panel = byId('builderSourcePanel');
    const button = byId('builderSource');
    const mount = byId('builderSourceEditor');
    const reset = byId('builderSourceReset');
    const status = byId('builderSourceStatus');
    const split = byId('builderSourceResize');
    const fileSplit = byId('builderFileResize');
    const explorer = byId('builderProjectExplorer');
    const wrap = byId('builderSourceWrap');
    const parts = byId('builderHeaderSourcePart');
    const resizeSource = mountSourceResize(split,panel,panel.parentElement,'--builder-source-size',.5,[260,220],matchMedia('(max-width: 760px)'));
    const resizeFiles = mountSourceResize(fileSplit,explorer,explorer.parentElement,'--builder-file-width',.32,[104,145]);
    let editor;
    let block;
    let syncing = false;
    let editing = false;
    let opening = false;
    let projectMode = true;
    const project = mountProjectSource({site,currentPage,selectPage,editingRegion:preferBlock,remember,
        changed:() => changed(true),setText,status,reset});
    const fragment = () => parts.value ? {block,part:parts.value} : null;

    function setText(value, extension, readOnly) {
        syncing = true;
        editor.session.setMode('ace/mode/' + ({html:'html',css:'css',js:'javascript'}[extension] ?? 'text'));
        editor.setValue(value,-1);
        editor.session.setScrollLeft(0);
        editor.session.getUndoManager().reset();
        editor.setReadOnly(readOnly);
        syncing = false;
    }
    function switchMode(fullProject) {
        projectMode = fullProject;
        byId('builderProjectSource').setAttribute('aria-pressed',String(fullProject));
        byId('builderBlockSource').setAttribute('aria-pressed',String(!fullProject));
        explorer.hidden = fileSplit.hidden = !fullProject;
        byId('builderNewSourceFile').hidden = true;
        byId('builderAddSourceFile').setAttribute('aria-expanded','false');
        if (!fullProject) {
            byId('builderSourceImage').hidden = true;
            const video = byId('builderSourceVideo');
            video.hidden = true;
            if (!video.paused) video.pause();
            mount.hidden = false;
        }
        sync(true);
        resizeFiles();
        editor?.resize();
    }
    byId('builderProjectSource').onclick = () => switchMode(true);
    byId('builderBlockSource').onclick = () => switchMode(false);
    parts.onchange = () => sync(true);
    wrap.onclick = () => {
        const enabled = wrap.getAttribute('aria-pressed') !== 'true';
        wrap.setAttribute('aria-pressed',String(enabled));
        editor?.session.setUseWrapMode(enabled);
    };

    function sync(updateText = false) {
        if (panel.hidden || !editor) return;
        if (projectMode) { parts.hidden = true; project.sync(updateText); return; }
        const selected = selectedBlock();
        parts.hidden = selected?.type !== 'header' || selected.layout === 'topbar' || typeof selected.html === 'string';
        if (block !== selected || parts.hidden) parts.value = '';
        const partial = fragment();
        if (block !== selected || updateText) {
            block = selected;
            editing = false;
            setText(block ? blockContent(block,null,false,'',true,parts.value) : '', 'html', !block);
            status.textContent = block ? 'Edits update the preview as you type.' : 'Select a block in the preview or Outline.';
        }
        byId('builderSourceLabel').textContent = block ? label(block) + ' · HTML' : 'Block HTML';
        editor.setReadOnly(!block);
        reset.title = 'Restore generated HTML';
        reset.setAttribute('aria-label',reset.title);
        reset.hidden = partial ? layoutFileSource(partial) === undefined : typeof block?.html !== 'string';
    }

    button.onclick = async () => {
        if (opening) return;
        panel.hidden = !panel.hidden;
        split.hidden = panel.hidden;
        button.setAttribute('aria-expanded',String(!panel.hidden));
        opened(!panel.hidden);
        if (panel.hidden) return;
        resizeSource();
        resizeFiles();
        if (!editor) {
            opening = true;
            status.textContent = 'Loading HTML editor…';
            try {
                const ace = await loadAce();
                editor = ace.edit(mount);
                editor.setOptions({
                    mode:'ace/mode/html', wrap:wrap.getAttribute('aria-pressed') === 'true', showPrintMargin:false, useWorker:false,
                    theme:document.documentElement.dataset.mode === 'dark' ? 'ace/theme/monokai' : 'ace/theme/eclipse',
                    textInputAriaLabel:'Source code',
                });
                editor.on('blur', () => { editing = false; project.blur(); });
                editor.on('change', () => {
                    if (syncing) return;
                    const value = editor.getValue();
                    if (projectMode) { project.input(value); return; }
                    if (!block) return;
                    if (value.length > sourceLimit) {
                        status.textContent = 'This block exceeds the 32,000-character HTML limit.';
                        return;
                    }
                    const result = cleanSource(value);
                    if (result.html.length > sourceLimit) {
                        status.textContent = 'This block exceeds the 32,000-character HTML limit.';
                        return;
                    }
                    status.textContent = result.filtered
                        ? 'Unsupported tags or attributes were removed from the preview and draft.'
                        : 'Edits update the preview as you type.';
                    const partial = fragment();
                    const source = partial ? layoutFileSource(partial) : block.html;
                    if (result.html === source) return;
                    if (!editing) remember();
                    editing = true;
                    const firstEdit = source === undefined;
                    if (partial) writeLayoutFile(partial,result.html);
                    else block.html = result.html;
                    reset.hidden = false;
                    changed(firstEdit);
                });
                new ResizeObserver(() => editor.resize()).observe(mount);
            } catch (error) {
                status.textContent = error.message;
            } finally {
                opening = false;
            }
        }
        if (projectMode && preferBlock()) switchMode(false);
        else sync(true);
        editor?.resize();
    };

    reset.onclick = async () => {
        if (projectMode) { await project.restore(); return; }
        const edited = block;
        const partial = fragment();
        if (!edited || !await decide('Restore the original block and discard its custom HTML?', 'Restore generated HTML', reset)) return;
        if (edited !== selectedBlock() || (partial?.part ?? '') !== parts.value) return;
        remember();
        if (partial) writeLayoutFile(partial);
        else delete edited.html;
        sync(true);
        changed(true);
    };
    sync.openFile = async path => {
        if (panel.hidden) await button.onclick();
        if (!editor) return;
        if (!projectMode) switchMode(true);
        project.select(path);
    };
    return sync;
}
