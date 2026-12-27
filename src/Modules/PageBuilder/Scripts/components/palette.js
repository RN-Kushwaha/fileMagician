import { createElement, Eye, Trash2 } from 'lucide';
import { byId } from '../../../../Shared/Scripts/api.js';
import { hidePanel, showPanel } from '../../../../Shared/Scripts/panels.js';
import { blocks, newBlock, renderBlock } from '../layouts/layout.js';
import { elementIconCatalog, iconAnimations, iconLabel, iconNode, iconPositions, iconTargets,
    readIconLayout } from './elementIcons.js';
import { fieldIcon, inlineField, setFieldIcon } from './inlineFields.js';
import { mountSavedComponents } from '../projects/savedAssets.js';
import { componentPresets } from '../presets/presets.js';
import { previewTemplate } from '../presets/templatePreview.js';
import { componentCategories, componentCategory } from './componentCategories.js';
import { mountMediaPicker } from '../media/mediaPicker.js';

export function mountPalette({ model, activeBlocks, copyLibraryImages, focusBlock, insert, inspect,
    previewTheme, remember, sourceOnly, startDrag, syncSource, thumbnailStyles, tools, updatePreview, url,
    workspaceMedia }) {
    function addButton(parent, name, create, content, onClick, assets) {
        const button = document.createElement('button');
        button.type = 'button';
        button.setAttribute('aria-label', 'Add ' + name.toLowerCase());
        button.title = button.getAttribute('aria-label');
        button.append(...content);
        button.draggable = true;
        button.onclick = onClick ?? (() => insert(create(),activeBlocks().length,false,assets));
        button.ondragstart = event => startDrag(event, {create,assets});
        parent.append(button);
        return button;
    }

    const presets = byId('builderPresets');
    const images = byId('builderImages');
    let imageTarget;
    const libraryPanels = {builderPresetsTab:byId('builderComponents'),
        builderImagesTab:images,builderIconsTab:byId('builderIcons')};
    function showLibrary(id, target) {
        imageTarget = target;
        for (const [key,panel] of Object.entries(libraryPanels)) {
            panel.hidden = key !== id;
            const tab = byId(key);
            tab.setAttribute('aria-selected',String(key === id));
            tab.tabIndex = key === id ? 0 : -1;
        }
        if (id === 'builderIconsTab') syncIconTargets();
        if (id === 'builderImagesTab') {
            showMedia(target);
        }
    }
    const libraryTabs = Object.keys(libraryPanels);
    for (const [index,id] of libraryTabs.entries()) {
        const tab = byId(id);
        tab.onclick = () => showLibrary(id);
        tab.onkeydown = event => {
            const offsets = {ArrowLeft:-1,ArrowRight:1};
            if (!Object.hasOwn(offsets,event.key)) return;
            event.preventDefault();
            const next = libraryTabs[(index + offsets[event.key] + libraryTabs.length) % libraryTabs.length];
            showLibrary(next);
            byId(next).focus();
        };
    }

    function componentThumbnail(create, thumbnail = document.createElement('span'), assets) {
        thumbnail.className = 'builderCardPreview';
        thumbnail.setAttribute('aria-hidden','true');
        const shadow = thumbnail.attachShadow({mode:'open'});
        const content = document.createElement('div');
        content.className = 'componentPreview';
        content.inert = true;
        const block = create();
        if (block.type === 'image' && !block.url) block.url = 'placeholder:404-lost-compass';
        content.innerHTML = renderBlock(block,url => assets?.[url] ?? model.site.images?.[url] ?? '',false,null,'',false);
        if (block.type === 'spacer') content.classList.add('componentSpacer');
        shadow.append(content);
        shadow.adoptedStyleSheets = [thumbnailStyles];
        thumbnail.dataset.rendered = '';
        return thumbnail;
    }
    const presetCategory = byId('builderPresetCategory');
    const presetSearch = byId('builderPresetSearch');
    const presetThumbnails = new Map();
    let savedPresets = [];
    let removePreset;
    const presetObserver = new IntersectionObserver(entries => {
        for (const {target,isIntersecting} of entries) {
            const item = presetThumbnails.get(target);
            if (!isIntersecting || !item) continue;
            presetObserver.unobserve(target);
            presetThumbnails.delete(target);
            componentThumbnail(item.create,target,item.assets);
        }
    },{rootMargin:'100px'});
    presetCategory.append(new Option('All categories',''),...Object.entries(componentCategories).map(([key,name]) => new Option(name,key)));

    function libraryGroup(parent, label, key) {
        const group = document.createElement('section');
        group.dataset.category = key;
        const heading = document.createElement('h3');
        heading.textContent = label;
        const grid = document.createElement('div');
        grid.className = 'builderCards';
        group.append(heading,grid);
        parent.append(group);
        return grid;
    }

    function showPresets() {
        presetObserver.disconnect();
        presetThumbnails.clear();
        presets.replaceChildren();
        const search = presetSearch.value.trim().toLowerCase();
        const entries = [...componentPresets,...savedPresets.map(entry => ({
            name:entry.name,category:componentCategory(entry.block),create:() => structuredClone(entry.block),entry,assets:entry.images,
        }))];
        for (const [category,label] of Object.entries(componentCategories)) {
            if (presetCategory.value && category !== presetCategory.value) continue;
            if (model.regionEdit && !(model.regionEdit.region === 'header' ? ['top','menu'].includes(category) : category === 'footer')) continue;
            const matches = entries.filter(item => item.category === category
                && (!search || (item.name + ' ' + label).toLowerCase().includes(search)));
            if (!matches.length) continue;
            const grid = libraryGroup(presets,label,category);
            for (const {name,create,entry,assets} of matches) {
                const row = document.createElement('div');
                row.className = 'builderComponentCard';
                const thumbnail = document.createElement('span');
                thumbnail.className = 'builderCardPreview';
                thumbnail.setAttribute('aria-hidden','true');
                const caption = document.createElement('span');
                caption.className = 'builderPresetLabel';
                caption.textContent = name;
                addButton(row,name,create,[thumbnail,caption],undefined,assets);
                const view = document.createElement('button');
                view.type = 'button';
                view.className = 'iconButton builderPreviewPreset';
                view.setAttribute('aria-label','Preview ' + name);
                view.title = view.getAttribute('aria-label');
                view.append(createElement(Eye,{'aria-hidden':'true'}));
                view.onclick = () => {
                    const panel = byId('builderComponentPreviewPanel');
                    const component = create();
                    if (component.type === 'image' && !component.url) component.url = 'placeholder:404-lost-compass';
                    previewTemplate(byId('builderComponentPreview'),byId('builderComponentPreviewTitle'),{
                        title:name,blocks:[component],theme:model.site.theme,site:model.site,previewTheme:previewTheme.value,
                    },url => assets?.[url] ?? workspaceMedia(url));
                    byId('builderInsertPreviewedComponent').onclick = () => {
                        hidePanel(panel);
                        insert(create(),activeBlocks().length,false,assets);
                    };
                    showPanel(panel,view);
                };
                row.append(view);
                presetThumbnails.set(thumbnail,{create,assets});
                presetObserver.observe(thumbnail);
                if (entry) {
                    const discard = document.createElement('button');
                    discard.type = 'button';
                    discard.className = 'iconButton builderDiscardPreset';
                    discard.setAttribute('aria-label','Remove saved component ' + name);
                    discard.title = discard.getAttribute('aria-label');
                    discard.append(createElement(Trash2,{'aria-hidden':'true'}));
                    discard.onclick = () => removePreset(entry,discard);
                    row.append(discard);
                }
                grid.append(row);
            }
        }
        byId('builderPresetEmpty').hidden = !!presets.childElementCount;
    }
    presetCategory.onchange = showPresets;
    presetSearch.oninput = showPresets;
    showPresets();
    const saveComponent = mountSavedComponents((entries,remove) => {
        savedPresets = entries;
        removePreset = remove;
        showPresets();
    });

    const iconTarget = byId('builderIconTarget');
    const iconSearch = byId('builderIconSearch');
    const iconCategory = byId('builderIconCategory');
    const iconPageSize = 96;
    let iconMatches = [];
    iconCategory.append(new Option('All categories',''),
        ...[...new Set(elementIconCatalog.map(item => item.category))].map(category => new Option(category,category)));
    const iconChoices = byId('builderIconChoices');
    const iconResults = byId('builderIconResults');
    const iconSentinel = byId('builderIconSentinel');
    const iconObserver = new IntersectionObserver(entries => {
        if (entries.some(entry => entry.isIntersecting)) appendIconChoices();
    },{root:iconResults,rootMargin:'0px 0px 80px 0px'});
    const clearIcon = byId('builderClearIcon');
    const iconPosition = byId('builderIconPosition');
    const iconOffset = byId('builderIconOffset');
    const iconAnimation = byId('builderIconAnimation');
    for (const [select,values] of [[iconPosition,iconPositions],[iconAnimation,iconAnimations]]) {
        select.append(...Object.entries(values).map(([value,label]) => new Option(label,value)));
    }
    let previousIconBlock;
    let requestedIconField;
    function openIconOptions(index,key) {
        focusBlock(index,false);
        if (tools.hidden) byId('toggleExplorer').click();
        requestedIconField = key;
        showLibrary('builderIconsTab');
    }
    function syncIconTargets() {
        const block = sourceOnly() ? null : activeBlocks()[model.selected];
        const previous = block === previousIconBlock ? iconTarget.value : '';
        previousIconBlock = block;
        const choices = block && typeof block.html !== 'string' ? Object.entries(iconTargets).filter(([key]) =>
            key === 'standalone' ? block.type === 'icon' : Object.hasOwn(blocks[block.type].fields,key)) : [];
        const extra = new Set(Object.keys(block?.iconLayout ?? {}));
        if (requestedIconField) extra.add(requestedIconField);
        for (const key of extra) {
            if (!choices.some(([id]) => id === key) && inlineField(block,key)?.icon) {
                const {target,property} = inlineField(block,key);
                choices.push([key,target[property] || key]);
            }
        }
        iconTarget.replaceChildren(...choices.map(([key,label]) => new Option(label,key)),new Option('New icon block','new'));
        const next = requestedIconField ?? previous;
        requestedIconField = undefined;
        if ([...iconTarget.options].some(option => option.value === next)) iconTarget.value = next;
        renderIconChoices();
    }
    function renderIconChoices(count = Math.max(iconPageSize,iconChoices.children.length)) {
        const key = iconTarget.value;
        const current = previousIconBlock && fieldIcon(previousIconBlock,key);
        byId('builderIconOptions').hidden = !current || key === 'standalone';
        const options = readIconLayout(previousIconBlock?.iconLayout?.[key]);
        iconPosition.value = options.position;
        iconAnimation.value = options.animation;
        iconOffset.value = options.offset ?? '';
        byId('builderIconOffsetField').hidden = options.position !== 'inside';
        const filter = iconSearch.value.trim().toLowerCase();
        clearIcon.hidden = !current || iconTarget.value === 'standalone';
        iconMatches = elementIconCatalog.filter(item => (!iconCategory.value || item.category === iconCategory.value)
            && (item.name ?? iconLabel(item.key)).toLowerCase().includes(filter));
        iconChoices.replaceChildren();
        appendIconChoices(count);
    }
    function appendIconChoices(count = iconPageSize) {
        iconObserver.unobserve(iconSentinel);
        const start = iconChoices.children.length;
        const current = previousIconBlock && fieldIcon(previousIconBlock,iconTarget.value);
        for (const {key:id,name = iconLabel(id)} of iconMatches.slice(start,start + count)) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'iconButton';
            button.setAttribute('aria-label','Use ' + name + ' icon');
            button.setAttribute('aria-pressed',String(current === id));
            button.title = name;
            button.append(iconNode(id));
            button.draggable = true;
            button.ondragstart = event => startDrag(event,{icon:id,create:() => ({...newBlock('icon'),icons:{standalone:id}})});
            button.onclick = () => {
                if (iconTarget.value === 'new') insert({...newBlock('icon'),icons:{standalone:id}},activeBlocks().length);
                else {
                    remember();
                    setFieldIcon(previousIconBlock,iconTarget.value,id);
                    syncSource(true);
                    updatePreview();
                    renderIconChoices();
                    iconChoices.querySelector('[aria-pressed=true]')?.focus();
                }
            };
            iconChoices.append(button);
        }
        iconSentinel.hidden = iconChoices.children.length >= iconMatches.length;
        if (!iconSentinel.hidden) iconObserver.observe(iconSentinel);
    }
    iconChoices.onfocusin = event => {
        if (!iconSentinel.hidden && event.target === iconChoices.lastElementChild) appendIconChoices();
    };
    for (const input of [iconPosition,iconOffset,iconAnimation]) {
        input.onchange = () => {
            if (!previousIconBlock || !input.validity.valid) return;
            remember();
            (previousIconBlock.iconLayout ??= {})[iconTarget.value] = readIconLayout({
                position:iconPosition.value, animation:iconAnimation.value, offset:iconOffset.valueAsNumber,
            });
            byId('builderIconOffsetField').hidden = iconPosition.value !== 'inside';
            syncSource(true);
            updatePreview();
        };
    }
    iconTarget.onchange = () => renderIconChoices();
    iconSearch.oninput = iconCategory.onchange = () => {
        iconResults.scrollTop = 0;
        renderIconChoices(iconPageSize);
    };
    clearIcon.onclick = () => {
        remember();
        const key = iconTarget.value;
        const field = inlineField(previousIconBlock,key);
        if (field?.icon) delete field.target[field.icon];
        else delete previousIconBlock.icons[key];
        if (previousIconBlock.iconLayout) delete previousIconBlock.iconLayout[key];
        syncSource(true);
        updatePreview();
        renderIconChoices();
        iconTarget.focus();
    };
    const showMedia = mountMediaPicker({
        group:libraryGroup, addButton, projectImages:() => model.site.images ?? {},
        refresh() {
            inspect();
            syncSource(true);
            updatePreview();
        },
        choose(item,create,assets) {
            if (!imageTarget || imageTarget !== activeBlocks()[model.selected]) {
                insert(create(),activeBlocks().length,false,assets);
                return;
            }
            remember();
            if (!copyLibraryImages(assets)) return;
            imageTarget[imageTarget.type === 'image' ? 'url' : 'image'] = item.value;
            imageTarget.alt = item.alt;
            inspect();
            syncSource(true);
            updatePreview();
        },
    });
    return { iconPosition, openIconOptions, presetCategory, presetSearch, saveComponent, showLibrary,
    showPresets, syncIconTargets };
}
