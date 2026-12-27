import { byId, request } from '../../../../Shared/Scripts/api.js';
import { confirmRemoval, decide, hidePanel, showPanel } from '../../../../Shared/Scripts/panels.js';
import { routeUrl } from '../../../../Shared/Scripts/routes.js';
import { readLayout } from '../layouts/layout.js';
import { newSite } from './site.js';
import { mountStarterPicker } from '../presets/starterPicker.js';
import { readProjectImages } from './projectImages.js';
import { mountProjectManager } from './projectManager.js';

const idPattern = /^[a-f0-9]{32}$/;
const makeId = () => Array.from(crypto.getRandomValues(new Uint8Array(16)),byte => byte.toString(16).padStart(2,'0')).join('');

async function readCollection(url) {
    const response = await request(url);
    const entries = response.text ? JSON.parse(response.text) : [];
    if (!Array.isArray(entries)) throw new Error('This builder collection could not be opened.');
    return {...response,entries:entries.filter(entry => idPattern.test(entry?.id ?? '') && typeof entry?.name === 'string')};
}

async function updateCollection(url,update) {
    for (let attempt = 0; ; attempt++) {
        const {entries, revision} = await readCollection(url);
        const next = update(entries);
        if (next === entries) return entries;
        try {
            await request(url,{text:JSON.stringify(next),revision});
            return next;
        } catch (error) {
            if (error.status !== 409 || attempt >= 2) throw error;
        }
    }
}

export function mountProjects(scope, siteId, currentName, deletion) {
    const endpoint = routeUrl('builderDraft',{scope,collection:'projects'});
    const picker = byId('builderProjectPicker');
    const add = byId('builderNewProject');
    const remove = byId('builderDeleteProject');
    const panel = byId('builderProjectPanel');
    const form = byId('builderProjectForm');
    const input = byId('builderProjectName');
    const error = byId('builderProjectError');
    const submit = form.querySelector('button[type=submit]');
    const starter = mountStarterPicker(form);
    let entries = [];
    let deleting = false;

    function sync() {
        const choices = entries.map(entry => new Option(entry.name,entry.id));
        if (siteId && !entries.some(entry => entry.id === siteId)) choices.push(new Option(currentName(),siteId));
        picker.replaceChildren(new Option(siteId ? 'Default project' : currentName(),''),...choices);
        picker.value = siteId;
        picker.title = picker.selectedOptions[0]?.textContent ?? 'Builder project';
        remove.hidden = !siteId || !entries.some(entry => entry.id === siteId);
        remove.disabled = deleting;
    }

    function open(id, page = '') {
        const next = new URL(location.href);
        if (id) next.searchParams.set('site',id);
        else next.searchParams.delete('site');
        if (page) next.searchParams.set('page',page);
        else next.searchParams.delete('page');
        location.assign(next);
    }
    picker.onchange = () => open(picker.value);
    function closeDeleted() {
        deletion.discard();
        open('');
    }
    mountProjectManager({siteId,open,
        async load() {
            ({entries} = await readCollection(endpoint));
            sync();
            return entries;
        },
        async manage(id,action,name) {
            const url = routeUrl('builderDraft',{scope,site:id});
            const payload = {action,...(name === undefined ? {} : {name})};
            if (action !== 'duplicate') {
                if (id === siteId) {
                    payload.revision = deletion.revision();
                    if (!payload.revision) throw new Error('Wait for the current draft to finish loading or saving.');
                } else if (action === 'delete') {
                    payload.revision = (await request(url)).revision;
                }
            }
            const result = await request(url,payload);
            entries = result.projects;
            sync();
            if (id === siteId) {
                if (action === 'delete') closeDeleted();
                else if (action === 'rename') deletion.renamed(result.project.name,result.revision);
            }
            return result;
        },
    });
    remove.onclick = async () => {
        if (deleting || !siteId || !deletion.revision()) return;
        if (!await decide('Permanently delete the “' + currentName() + '” draft and its unsaved edits?',
            'Delete project',remove) || !deletion.revision()) return;
        deleting = true;
        sync();
        try {
            await request(routeUrl('builderDraft',{scope,site:siteId}),{action:'delete',revision:deletion.revision()});
            closeDeleted();
        } catch (failure) {
            deletion.error(failure.message);
        } finally {
            deleting = false;
            sync();
        }
    };
    add.onclick = () => {
        error.textContent = '';
        input.value = '';
        starter.open();
        showPanel(panel,add);
        input.focus();
    };
    form.onsubmit = async event => {
        event.preventDefault();
        const name = input.value.trim();
        if (!name || submit.disabled) return;
        starter.setBusy(true);
        error.textContent = '';
        try {
            const id = makeId();
            const draft = {...newSite(name),...starter.create(name)};
            if (entries.length >= 50) throw new Error('This workspace already has 50 builder projects.');
            const url = routeUrl('builderDraft',{scope,site:id});
            const {revision} = await request(url);
            await request(url,{text:JSON.stringify(draft),revision});
            entries = await updateCollection(endpoint,items => {
                if (items.length >= 50) throw new Error('This workspace already has 50 builder projects.');
                return [...items,{id,name}];
            });
            open(id,draft.pages[0].id);
        } catch (failure) {
            error.textContent = failure.message;
        } finally {
            starter.setBusy(false);
        }
    };
    sync();
    readCollection(endpoint).then(data => { entries = data.entries; sync(); }).catch(failure => { picker.title = failure.message; });
    return {
        sync,
        closeDeleted,
        async rename(name) {
            if (!siteId || entries.find(entry => entry.id === siteId)?.name === name) return;
            entries = await updateCollection(endpoint,items => {
                if (items.find(entry => entry.id === siteId)?.name === name) return items;
                return items.map(entry => entry.id === siteId ? {...entry,name} : entry);
            });
            sync();
        },
    };
}

export function mountSavedComponents(render) {
    const endpoint = routeUrl('builderDraft',{scope:'account',collection:'components'});
    const panel = byId('builderSaveComponentPanel');
    const form = byId('builderSaveComponentForm');
    const input = byId('builderComponentName');
    const submit = form.querySelector('button[type=submit]');
    const error = byId('builderComponentError');
    const hint = byId('builderSavedHint');
    let pending;
    function sync(entries) {
        const valid = entries.flatMap(entry => {
            try {
                return [{...entry,images:readProjectImages(entry.images),block:readLayout(JSON.stringify({version:1,blocks:[entry.block]})).blocks[0]}];
            } catch { return []; }
        });
        render(valid,remove);
        hint.hidden = true;
    }
    async function remove(entry,trigger) {
        if (!await confirmRemoval('Delete saved component', trigger)) return;
        try {
            sync(await updateCollection(endpoint,items => items.filter(item => item.id !== entry.id)));
        } catch (failure) {
            hint.hidden = false;
            hint.textContent = failure.message;
        }
    }
    form.onsubmit = async event => {
        event.preventDefault();
        const name = input.value.trim();
        if (!pending || !name || submit.disabled) return;
        submit.disabled = true;
        try {
            const item = {id:makeId(),name,...pending};
            sync(await updateCollection(endpoint,items => {
                if (items.length >= 60) throw new Error('The library already has 60 saved components.');
                return [...items,item];
            }));
            hidePanel(panel);
        } catch (failure) {
            error.textContent = failure.message;
        } finally {
            submit.disabled = false;
        }
    };
    readCollection(endpoint).then(data => sync(data.entries)).catch(failure => {
        hint.hidden = false;
        hint.textContent = failure.message;
    });
    return (block,name,trigger,images) => {
        pending = {block:structuredClone(block),...(Object.keys(images).length ? {images} : {})};
        input.value = name.slice(0,100);
        error.textContent = '';
        showPanel(panel,trigger);
        input.select();
    };
}
