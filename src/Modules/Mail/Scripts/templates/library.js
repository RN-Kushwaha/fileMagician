import { Pencil, Trash2 } from 'lucide';
import { iconButton } from '../../../../Shared/Scripts/iconButton.js';
import { byId } from '../../../../Shared/Scripts/api.js';

// Both previews are sandboxed. Block network requests and disable link navigation.
export function previewDocument(html) {
    const policy = '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; base-uri \'none\'; form-action \'none\'">';
    return html.replace('<head>','<head>' + policy).replace(/<a href="[^"]*"/g,'<a');
}

// WebKit records a navigation when an existing frame's document changes.
// Mount the new document in place without adding a browser Back step.
export function loadPreview(frame,html) {
    const next = frame.nextSibling;
    const parent = frame.parentNode;
    frame.remove();
    frame.srcdoc = html;
    parent.insertBefore(frame,next);
}

function templateCard(name,preview,label,activate) {
    const card = document.createElement('article');
    const frame = document.createElement('iframe');
    frame.setAttribute('sandbox','');
    frame.setAttribute('aria-hidden','true');
    frame.tabIndex = -1;
    frame.inert = true;
    frame.loading = 'lazy';
    frame.srcdoc = previewDocument(preview);
    const footer = document.createElement('div');
    footer.className = 'compactToolbar';
    const button = document.createElement('button');
    button.type = 'button';
    button.title = button.textContent = name;
    button.onclick = activate;
    const detail = document.createElement('small');
    detail.textContent = label;
    footer.append(button,detail);
    card.append(frame,footer);
    return card;
}

export function mountLibrary(start,open,remove) {
    const gallery = byId('emailGallery');
    const search = byId('emailSearch');
    const category = byId('emailCategory');
    const hint = byId('emailGalleryHint');
    function filter() {
        const term = search.value.trim().toLowerCase();
        for (const card of gallery.children) {
            const matches = !category.value || card.dataset.kind === category.value || card.dataset.category === category.value;
            card.hidden = !matches || !card.textContent.toLowerCase().includes(term);
        }
        hint.hidden = !!gallery.querySelector(':scope > :not([hidden])');
        hint.textContent = 'No templates match these filters.';
    }
    search.oninput = category.onchange = filter;
    const designs = new Map([['new',{
        name:'Untitled template',subject:'',preheader:'',text:'',accent:'#315cc8',layout:'classic',
        blocks:[{type:'text',text:''}],
    }]]);
    byId('emailNew').onclick = () => start('new');
    function render(templates,starters) {
        if (starters) {
            gallery.replaceChildren();
            const groups = new Set(starters.map(item => item.category));
            category.querySelector('optgroup').replaceChildren(...Array.from(groups,name => new Option(name,name)));
            for (const {template,preview,category} of starters) {
                const key = 'starter-' + template.name.toLowerCase().replace(/[^a-z0-9]+/g,'-');
                designs.set(key,template);
                const card = templateCard(template.name,preview,'Built-in · ' + category,() => start(key));
                card.dataset.kind = 'builtin';
                card.dataset.category = category;
                gallery.append(card);
            }
        }
        for (const old of gallery.querySelectorAll('[data-kind=custom]')) old.remove();
        const custom = templates.map(item => {
            const edit = () => open(item.id);
            const card = templateCard(item.name,item.preview,'Custom · Version ' + item.version,edit);
            card.dataset.kind = 'custom';
            const trash = iconButton('Delete ' + item.name,Trash2,() => remove(item,trash));
            trash.classList.add('danger');
            card.lastElementChild.append(iconButton('Edit ' + item.name,Pencil,edit),trash);
            return card;
        });
        gallery.prepend(...custom);
        filter();
    }
    return {render,designs};
}
