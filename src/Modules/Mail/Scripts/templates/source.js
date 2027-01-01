import { loadAce } from '../../../Editor/Scripts/aceLoader.js';

export function templateSource(mount,change) {
    let editor, syncing = false, revision = 0, shell;
    // Only keep the visual model active if everything outside the head is byte-for-byte unchanged.
    function headOnly(value) {
        if (!shell || !value.startsWith(shell.before) || !value.endsWith(shell.after)) return null;
        return value.slice(shell.before.length, -shell.after.length);
    }
    function clear() {
        revision++;
        editor?.setReadOnly(true);
    }
    async function open(fetchSource,blocks) {
        clear();
        const token = revision;
        const [ace,{html}] = await Promise.all([loadAce(),fetchSource()]);
        if (token !== revision) return;
        const start = html.indexOf('<head>') + 6;
        const end = html.indexOf('</head>');
        shell = blocks && start >= 6 && end >= start
            ? {before:html.slice(0,start),after:html.slice(end)} : null;
        if (!editor) {
            editor = ace.edit(mount);
            editor.setOptions({
                mode:'ace/mode/html', wrap:true, showPrintMargin:false, useWorker:false,
                theme:document.documentElement.dataset.mode === 'dark' ? 'ace/theme/monokai' : 'ace/theme/eclipse',
                textInputAriaLabel:'Email HTML',
            });
            editor.on('change',() => {
                if (syncing) return;
                const value = editor.getValue();
                change(value,headOnly(value));
            });
            new ResizeObserver(() => editor.resize()).observe(mount);
        }
        syncing = true;
        editor.setValue(html,-1);
        editor.session.getUndoManager().reset();
        editor.setReadOnly(false);
        syncing = false;
        editor.resize();
    }
    return {open,clear};
}
