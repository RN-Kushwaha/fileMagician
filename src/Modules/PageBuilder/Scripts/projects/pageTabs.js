import { byId } from '../../../../Shared/Scripts/api.js';
import { confirmRemoval, hidePanel, showPanel } from '../../../../Shared/Scripts/panels.js';
import { dismissContextMenu } from '../../../../Shared/Scripts/overlay-motion.js';
import { industries, pageChoices, pagePreset, pageTypes } from '../presets/presets.js';
import { previewTemplate, templateCard } from '../presets/templatePreview.js';
import { homePage } from '../publishing/publishing.js';
import { maxPages, pageId } from './site.js';
import { splitLayoutBlocks } from '../layouts/siteLayouts.js';
import { fillLayoutPicker } from '../layouts/layoutControls.js';

export function mountPageTabs({ model, pageTitle, projectPicker, publishing, remember, save, selectPage,
    syncSource, syncStatus, updatePreview }) {
    const pages = byId('builderPages');
    const pageMenu = byId('builderPageMenu');
    const newPageButton = byId('builderNewPage'), removePage = byId('builderRemovePage');
    const pagePicker = byId('builderPagePicker'), pageForm = byId('builderPageForm');
    const templates = byId('builderPageTemplates'), industry = byId('builderIndustry'), newTitle = byId('builderPageName');
    let draggedPage;
    let menuPage;
    dismissContextMenu(pageMenu);
    function refreshPages() {
        projectPicker.sync();
        newPageButton.disabled = model.site.pages.length >= maxPages;
        removePage.disabled = model.site.pages.length === 1;
        const existing = [...pages.querySelectorAll('button[role=tab]')];
        const sameOrder = existing.length === model.site.pages.length
            && model.site.pages.every((item,index) => existing[index].id === 'builder-page-tab-' + item.id);
        const tabs = model.site.pages.map((item,index) => {
            const button = sameOrder ? existing[index] : document.createElement('button');
            const active = item === model.page;
            button.type = 'button';
            button.id = 'builder-page-tab-' + item.id;
            button.setAttribute('role','tab');
            button.setAttribute('aria-controls','builderPageWorkspace');
            button.setAttribute('aria-selected',String(active));
            button.tabIndex = active ? 0 : -1;
            setTabTitle(button,item);
            button.draggable = true;
            if (active) button.setAttribute('aria-current','page');
            else button.removeAttribute('aria-current');
            button.onclick = () => activatePageTab(item.id);
            button.ondblclick = () => renamePageTab(item,button);
            button.oncontextmenu = event => {
                event.preventDefault();
                showPageMenu(item,button,event);
            };
            button.ondragstart = event => {
                draggedPage = item;
                event.dataTransfer.setData('application/x-filemagician-page',item.id);
                event.dataTransfer.effectAllowed = 'move';
                button.dataset.dragging = '';
            };
            button.ondragend = clearPageDrop;
            return button;
        });
        if (!sameOrder) pages.replaceChildren(...tabs);
        byId('builderPageWorkspace').setAttribute('aria-labelledby','builder-page-tab-' + model.page.id);
        pages.querySelector('[aria-selected=true]')?.scrollIntoView({block:'nearest',inline:'nearest'});
    }

    function activatePageTab(id) {
        if (model.page.id !== id || model.regionEdit) selectPage(id,true);
        pages.querySelector('[aria-selected=true]')?.focus({preventScroll:true});
    }

    function setTabTitle(button,item) {
        button.textContent = item.title || 'Untitled page';
        button.title = button.textContent + ' · ' + item.id + '.html';
    }

    function renamePageTab(item,button) {
        const input = document.createElement('input');
        input.className = 'builderPageRename';
        input.setAttribute('aria-label','Page name');
        input.maxLength = 120;
        input.value = item.title;
        input.style.width = Math.max(100,button.offsetWidth) + 'px';
        button.hidden = true;
        button.after(input);
        function finish(save, focus = false) {
            if (!input.isConnected) return;
            const title = input.value.trim();
            if (save && title && title !== item.title) {
                remember();
                item.title = title;
                setTabTitle(button,item);
                if (model.page === item) {
                    pageTitle.value = title;
                    syncSource(true);
                    updatePreview();
                } else syncStatus();
            }
            input.remove();
            button.hidden = false;
            if (focus) button.focus({preventScroll:true});
        }
        input.onblur = () => finish(true);
        input.onkeydown = event => {
            if (event.isComposing || !['Escape','Enter'].includes(event.key)) return;
            event.preventDefault();
            finish(event.key === 'Enter',true);
        };
        input.focus({preventScroll:true});
        input.select();
    }

    function showPageMenu(item,button,point) {
        menuPage = {item,button};
        pageMenu.querySelector('[data-page-action="duplicate"]').disabled = model.site.pages.length >= maxPages;
        pageMenu.querySelector('[data-page-action="delete"]').disabled = model.site.pages.length <= 1;
        pageMenu.showPopover();
        const box = button.getBoundingClientRect();
        pageMenu.style.left = Math.max(4, Math.min(point?.clientX ?? box.left,innerWidth - pageMenu.offsetWidth - 4)) + 'px';
        pageMenu.style.top = Math.max(4, Math.min(point?.clientY ?? box.bottom,innerHeight - pageMenu.offsetHeight - 4)) + 'px';
        pageMenu.querySelector('button:not(:disabled)')?.focus({preventScroll:true});
    }

    pageMenu.onclick = event => {
        const action = event.target.closest('[data-page-action]')?.dataset.pageAction;
        if (!action || !menuPage || !model.site.pages.includes(menuPage.item)) return;
        const {item,button} = menuPage;
        pageMenu.hidePopover();
        if (action === 'duplicate') duplicatePage(item);
        else deletePage(item,button);
    };
    pageMenu.onkeydown = event => {
        if (event.key === 'Escape') menuPage?.button.focus({preventScroll:true});
    };

    function duplicatePage(item) {
        if (model.site.pages.length >= maxPages) return;
        remember();
        const title = (item.title || 'Untitled page').slice(0,115) + ' copy';
        const id = pageId(model.site,title);
        const copy = {...structuredClone(item),id,title};
        if (copy.seo) copy.seo.slug = '';
        if (Object.hasOwn(model.site.files ?? {},item.id + '.html')) model.site.files[id + '.html'] = model.site.files[item.id + '.html'];
        model.site.pages.splice(model.site.pages.indexOf(item) + 1,0,copy);
        activatePageTab(id);
    }

    function movePage(item,position) {
        const index = model.site.pages.indexOf(item);
        if (index === -1 || index === position || position < 0 || position >= model.site.pages.length) return;
        remember();
        model.site.home = homePage(model.site).id;
        model.site.pages.splice(index,1);
        model.site.pages.splice(position,0,item);
        refreshPages();
        publishing.sync();
        syncSource(true);
        syncStatus();
        pages.querySelector('#builder-page-tab-' + item.id)?.focus({preventScroll:true});
    }

    function clearPageDrop() {
        draggedPage = undefined;
        pages.querySelectorAll('[data-drop-edge],[data-dragging]').forEach(button => {
            delete button.dataset.dropEdge;
            delete button.dataset.dragging;
        });
    }
    function pageDropTarget(event) {
        const button = event.target.closest('button[role=tab]');
        if (!draggedPage || !button || !pages.contains(button)) return null;
        const box = button.getBoundingClientRect();
        const rtl = getComputedStyle(pages).direction === 'rtl';
        const after = (event.clientX > box.left + box.width / 2) !== rtl;
        return {button,after};
    }
    pages.ondragover = event => {
        if (!draggedPage) return;
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        const target = pageDropTarget(event);
        pages.querySelector('[data-drop-edge]')?.removeAttribute('data-drop-edge');
        if (target) target.button.dataset.dropEdge = target.after ? 'after' : 'before';
    };
    pages.ondragleave = event => {
        if (!pages.contains(event.relatedTarget)) pages.querySelector('[data-drop-edge]')?.removeAttribute('data-drop-edge');
    };
    pages.ondrop = event => {
        if (!draggedPage) return;
        event.preventDefault();
        const target = pageDropTarget(event);
        const item = draggedPage;
        clearPageDrop();
        if (!target) return;
        const edge = [...pages.querySelectorAll('button[role=tab]')].indexOf(target.button) + Number(target.after);
        movePage(item,edge - Number(model.site.pages.indexOf(item) < edge));
    };

    pages.onkeydown = event => {
        const button = event.target;
        if (!button.matches('[role=tab]')) return;
        const index = [...pages.querySelectorAll('button[role=tab]')].indexOf(button);
        const item = model.site.pages[index];
        if (event.key === 'F2' || event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) {
            event.preventDefault();
            if (event.key === 'F2') renamePageTab(item,button);
            else showPageMenu(item,button);
            return;
        }
        if (!['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
        event.preventDefault();
        const length = model.site.pages.length;
        const rtl = getComputedStyle(pages).direction === 'rtl';
        const step = (event.key === 'ArrowLeft' ? -1 : 1) * (rtl ? -1 : 1);
        if (event.altKey && event.key.startsWith('Arrow')) {
            movePage(item,index + step);
            return;
        }
        const next = event.key === 'Home' ? 0 : event.key === 'End' ? length - 1 : (index + step + length) % length;
        activatePageTab(model.site.pages[next].id);
    };
    industry.append(...Object.entries(industries).map(([key,value]) => new Option(value.label,key)));
    let templateType = 'home';
    const newPageLayout = byId('builderNewPageLayout');
    newPageLayout.onchange = () => pickPageTemplate(templateType);
    const templateName = type => pageTypes[type] ?? 'Untitled page';
    const templatePage = type => type === 'blank' ? {title:templateName(type),blocks:[]} : pagePreset(type,industry.value);
    function pickPageTemplate(type) {
        if (!newTitle.value.trim() || newTitle.value === templateName(templateType)) newTitle.value = templateName(type);
        templateType = type;
        for (const button of templates.children) button.setAttribute('aria-pressed',String(button.dataset.template === type));
        const draft = templatePage(type);
        const layout = newPageLayout.value;
        const preview = layout ? {...draft,site:model.site,layout,blocks:splitLayoutBlocks(draft.blocks).content} : draft;
        previewTemplate(byId('builderPagePreview'),byId('builderPagePreviewTitle'),preview);
    }
    function refreshPageTemplates() {
        const choices = [...pageChoices(industry.value),['blank','Blank page']];
        templates.replaceChildren(...choices.map(([type,label]) => templateCard(type,label,templatePage(type),() => pickPageTemplate(type))));
        pickPageTemplate(choices.some(([type]) => type === templateType) ? templateType : 'home');
    }
    newPageButton.onclick = () => {
        templateType = 'home';
        newTitle.value = '';
        fillLayoutPicker(newPageLayout,model.site,model.site.defaultLayout,'Standalone (template header and footer)');
        refreshPageTemplates();
        showPanel(pagePicker,newPageButton);
        templates.querySelector('[aria-pressed=true]')?.focus();
    };
    industry.onchange = refreshPageTemplates;
    pageForm.onsubmit = event => {
        event.preventDefault();
        if (model.site.pages.length >= maxPages || !newTitle.value.trim()) return;
        remember();
        const type = templateType;
        const title = newTitle.value.trim();
        const draft = templatePage(type);
        const id = pageId(model.site,draft.seo?.noindex ? '404' : title === pageTypes[type] ? type : title);
        const layout = newPageLayout.value;
        model.site.pages.push({id,title,...(draft.seo ? {seo:draft.seo} : {}),blocks:layout ? splitLayoutBlocks(draft.blocks).content : draft.blocks,...(layout ? {layout} : {})});
        hidePanel(pagePicker);
        selectPage(id,true);
    };
    removePage.onclick = () => deletePage(model.page,removePage);
    async function deletePage(item,trigger) {
        if (model.site.pages.length <= 1 || !model.site.pages.includes(item)) return;
        if (!await confirmRemoval('Delete page', trigger)
            || model.site.pages.length <= 1 || !model.site.pages.includes(item)) return;
        remember();
        const index = model.site.pages.indexOf(item);
        model.site.pages.splice(index,1);
        if (model.site.home === item.id) delete model.site.home;
        if (model.site.files) delete model.site.files[item.id + '.html'];
        if (model.page === item) activatePageTab(model.site.pages[Math.min(index,model.site.pages.length-1)].id);
        else {
            refreshPages();
            publishing.sync();
            syncSource(true);
            syncStatus();
            pages.querySelector('[aria-selected=true]')?.focus({preventScroll:true});
        }
    }
    return { refreshPages };
}
