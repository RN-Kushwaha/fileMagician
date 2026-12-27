import { byId, fail, request } from '../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../Shared/Scripts/routes.js';
import { closeWorkflow, openBatch, openWorkflow, workflow } from '../../Editor/Scripts/saveReview.js';
import { decodeContent } from '../../Editor/Scripts/encoding.js';
import { renderDiff } from '../../SourceControl/Scripts/diff.js';

function element(tag, text) {
    const node = document.createElement(tag);
    if (text) node.textContent = text;
    return node;
}

export function startWorkspaceSearch(openFile) {
    const trigger = byId('workspaceSearch');
    const api = (operation, data) => request(routeUrl('files',{operation}),data);
    trigger.onclick = () => {
        const body = workflow('Search workspace');
        const form = element('form');
        const query = element('input');
        query.type = 'search';
        query.required = true;
        query.maxLength = 200;
        const searchLabel = element('label','Search term ');
        searchLabel.append(query);

        const kind = element('select');
        kind.setAttribute('aria-label','Search in');
        for (const [value,name] of [['paths','File names and paths'],['text','File contents']]) {
            const option = element('option',name);
            option.value = value;
            kind.append(option);
        }
        const search = element('button','Search');
        search.type = 'submit';
        search.className = 'primary';
        const results = element('div');
        results.className = 'workspaceSearchResults';
        results.setAttribute('aria-live','polite');
        form.append(searchLabel,kind,search);
        body.append(form,results);
        let sequence = 0;
        function pending() {
            results.replaceChildren(element('p','Searching…'));
            return ++sequence;
        }
        form.onsubmit = async event => {
            event.preventDefault();
            const current = pending();
            try {
                const response = await api('search_workspace',{q:query.value,kind:kind.value});
                if (current !== sequence || !results.isConnected) return;
                results.replaceChildren();
                if (response.limited) results.append(element('p','Search limits reached. Narrow the search to see more relevant matches.'));
                if (!response.results.length) results.append(element('p','No matches.'));
                for (const item of response.results) {
                    const button = element('button', item.id + (item.line ? ' · line ' + item.line + ' · ' + item.matches + ' matches' : ''));
                    button.type = 'button';
                    button.onclick = () => { closeWorkflow(); openFile(item); };
                    results.append(button);
                }
            } catch (error) { if (current === sequence) results.replaceChildren(element('p',error.message)); }
        };
        if (document.body.dataset.saveMode !== 'readonly') {
            const label = element('label','Replace with ');
            const replacement = element('input');
            replacement.maxLength = 2000;
            label.append(replacement);
            const preview = element('button','Preview replacements');
            preview.type = 'button';
            form.append(label,preview);
            preview.onclick = async () => {
                if (!query.reportValidity()) return;
                const fields = {q:query.value,replacement:replacement.value};
                const current = pending();
                try {
                    const response = await api('preview_replacements',fields);
                    if (current !== sequence || !results.isConnected) return;
                    results.replaceChildren(element('p',response.limited ? 'Reviewing a limited set of matches. Refine the search to review more.' : 'Select the edits to stage.'));
                    if (!response.files.length) {
                        results.replaceChildren(element('p','No changes to review.'));
                        return;
                    }
                    const choices = [];
                    for (const file of response.files) {
                        const row = element('section');
                        row.className = 'publishEntry';
                        const label = element('label',file.id + ' ');
                        const checkbox = element('input');
                        checkbox.type = 'checkbox';
                        checkbox.checked = true;
                        label.prepend(checkbox);
                        const details = element('details');
                        details.className = 'editorReviewDiff';
                        details.append(element('summary','View diff'));
                        details.ontoggle = () => {
                            if (details.open && details.childElementCount === 1) {
                                renderDiff(details,decodeContent(file.before).text,decodeContent(file.after).text);
                            }
                        };
                        row.append(label,details);
                        choices.push({file,checkbox});
                        results.append(row);
                    }
                    const stage = element('button','Stage selected edits');
                    stage.type = 'button';
                    stage.className = 'primary';
                    stage.onclick = async () => {
                        const reviewed = choices.filter(item => item.checkbox.checked).map(({file}) => ({id:file.id,revision:file.revision}));
                        if (!reviewed.length) return;
                        stage.disabled = true;
                        try {
                            await api('stage_replacements',{...fields,reviewed:JSON.stringify(reviewed)});
                            if (results.isConnected) openBatch(trigger);
                        } catch (error) { fail(error); }
                        finally { stage.disabled = false; }
                    };
                    results.append(stage);
                } catch (error) { if (current === sequence) results.replaceChildren(element('p',error.message)); }
            };
        }
        openWorkflow(trigger);
        query.focus();
    };
    document.addEventListener('keydown',event => {
        if (event.defaultPrevented || event.altKey || event.shiftKey || !(event.metaKey || event.ctrlKey) || event.code !== 'KeyP'
            || event.target.closest('.drawer,[role="dialog"],:popover-open')) return;
        event.preventDefault();
        trigger.click();
    });
}
