import { byId } from '../../../../Shared/Scripts/api.js';
import { dateTimeLabel } from '../../../../Shared/Scripts/datetime.js';
import { blockMenu } from './blockControls.js';
import { previewDocument } from './library.js';

export function mountVersions(state,preview,restore) {
    const trigger = byId('emailVersion');
    const menu = byId('emailHistory');
    const list = byId('emailTemplateVersions');
    const dialog = byId('emailVersionPreview');
    const subject = byId('emailVersionSubject');
    const frame = dialog.querySelector('iframe');
    const apply = byId('emailRestoreVersion');
    let revision = 0;

    function close() {
        menu.hidePopover();
        dialog.close();
    }
    window.addEventListener('popstate',close);
    dialog.querySelector('header button').onclick = close;
    dialog.onclose = () => {
        if (dialog.open) return;
        revision++;
        // Clearing srcdoc on a mounted frame adds an about:blank Back step.
        frame.remove();
        frame.removeAttribute('srcdoc');
        trigger.focus({preventScroll:true});
    };

    async function inspect(number,snapshot) {
        menu.hidePopover();
        const token = ++revision;
        const {saved,dirty} = state();
        const current = saved.version === Number(number);
        dateTimeLabel(byId('emailVersionTitle'),snapshot.saved,'Version ' + number + ' · ');
        subject.textContent = 'Loading preview…';
        byId('emailRestoreHint').textContent = current ? 'Current saved version'
            : dirty ? 'Restoring replaces unsaved edits and saves a new version.' : 'Restoring saves a new version.';
        apply.hidden = current;
        frame.hidden = apply.disabled = true;
        dialog.showModal();
        try {
            const result = await preview(snapshot.template);
            if (token !== revision || !dialog.open || state().saved !== saved) return;
            subject.textContent = result.subject || '(No subject)';
            frame.srcdoc = previewDocument(result.html);
            if (!frame.isConnected) subject.after(frame);
            frame.hidden = false;
            apply.disabled = current;
            apply.onclick = () => {
                close();
                restore(number);
            };
        } catch (error) {
            if (token === revision) subject.textContent = error.message;
        }
    }

    blockMenu(menu,byId('emailToolbar'))(trigger,() => {
        const {saved} = state();
        list.replaceChildren(...Object.entries(saved.versions).reverse().map(([number,snapshot]) => {
            const button = document.createElement('button');
            button.type = 'button';
            const time = dateTimeLabel(document.createElement('time'),snapshot.saved);
            time.dateTime = new Date(snapshot.saved * 1000).toISOString();
            const current = saved.version === Number(number);
            if (current) button.setAttribute('aria-current','true');
            button.append('Version ' + number + (current ? ' · Current' : ''),time);
            button.onclick = () => inspect(number,snapshot);
            return button;
        }));
    });

    return {
        close,
        update(label) {
            const {saved,dirty} = state();
            const draftState = byId('emailDraftState');
            const text = label || (dirty ? 'Unsaved' : saved ? 'Saved' : 'New template');
            trigger.hidden = !saved;
            draftState.hidden = !!saved;
            const labelNode = saved ? byId('emailDesignState') : draftState;
            const next = saved ? text + ' · Version ' + saved.version : text;
            if (labelNode.textContent !== next) labelNode.textContent = next;
        },
    };
}
