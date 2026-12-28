import { mountFormInbox } from '../../Mail/Scripts/inbox/inbox.js';
import { CodeXml, Copy, createIcons, FileArchive, FileJson, Folder, Folders, Globe, Inbox, LayoutTemplate,
    Layers2, ListTree, LogOut, Monitor, Palette, Play, PanelRight, Plus, Redo2, RotateCcw, Save,
    SlidersHorizontal, Smartphone, Sparkles, Trash2, Undo2, Upload, UserRound, WrapText, X } from 'lucide';
import { closeProfile, startProfile } from '../../Auth/Scripts/profile.js';
import { byId, request } from '../../../Shared/Scripts/api.js';
import { startEditorSidebars } from '../../../Shared/Scripts/editorSidebars.js';
import { confirmRemoval, decide } from '../../../Shared/Scripts/panels.js';
import { routeUrl } from '../../../Shared/Scripts/routes.js';
import { allowDiscardingDrafts, protectBuilderDrafts } from '../../../Shared/Scripts/session.js';
import { startSidebarResize } from '../../../Shared/Scripts/sidebarResize.js';
import { startSettingsDrawer } from '../../../Shared/Scripts/systemView.js';
import { startProjectNotes } from '../../Notes/Scripts/project-notes.js';
import { blocks, maxBlocks, pageHtml, pageStyles, readLayout } from './layouts/layout.js';
import { inlineField } from './components/inlineFields.js';
import { startImageParallax } from './media/imageStyle.js';
import { startLazyMedia, startThemeSwitch } from './publishing/siteFeatures.js';
import { startMenus } from './navigation/navigation.js';
import { followPreviewLinks, scrollPreviewAnchor, showPreviewMessage } from './preview/previewNavigation.js';
import { startForms } from './forms/formDelivery.js';
import { mountProjects } from './projects/savedAssets.js';
import { bindCanvas, bindControlPlacement } from './canvas/canvasControls.js';
import { libraryMedia } from '../../MediaLibrary/Scripts/mediaLibrary.js';
import { imagesForBlock, readProjectImages } from './projects/projectImages.js';
import { adoptLocalDraft, recoverLocalDraft, removeLocalDrafts, writeLocalDraft } from './projects/localDraft.js';
import { mountMotionControls, previewMotion } from './canvas/motionControls.js';
import { blockMotion } from './canvas/motion.js';
import { mountPublishing } from './publishing/publishingControls.js';
import { homePage, previewRoutes, readAppearance } from './publishing/publishing.js';
import { newSite, readSite } from './projects/site.js';
import { blockRegion, maxRegionBlocks, pageLayout, splitLayoutBlocks } from './layouts/siteLayouts.js';
import { mountLayoutControls } from './layouts/layoutControls.js';
import { sourcePreview, stylePath } from './export/projectFiles.js';
import { mountSourceEditor } from './source/sourceEditor.js';
import { mountTheme } from './themes/themeControls.js';
import { mountPageTabs } from './projects/pageTabs.js';
import { mountDrag } from './canvas/drag.js';
import { mountInspector } from './components/inspector.js';
import { mountPalette } from './components/palette.js';
import { mountExportActions } from './export/actions.js';

const root = byId('builder');
const outline = byId('builderOutline');
const settings = byId('builderProperties');
const preview = byId('builderPreview');
const canvas = byId('builderCanvas');
const dropLine = byId('builderDropLine');
const status = byId('builderStatus');
const save = byId('builderSave');
const undo = byId('builderUndo');
const redo = byId('builderRedo');
const clearPage = byId('builderClearPage');
const file = byId('builderFile');
const scope = document.body.dataset.builderScope;
const siteId = document.body.dataset.builderSite;
const url = routeUrl('builderDraft', {scope,...(siteId ? {site:siteId} : {})});
const contextName = byId('builderSiteLabel').textContent;
const siteName = byId('builderSiteName'), pageTitle = byId('builderTitle');
let site = newSite(contextName);
let page = site.pages[0];
let selected = 0;
let regionEdit;
const activeBlocks = () => regionEdit?.blocks ?? page.blocks;
const sourceOnly = () => !regionEdit && pageHasSource();
let savedText = JSON.stringify(site);
let localTimer;
let lastLocalText;
let localReady = false;
let revision;
let hasStored = false;
let busy = false;
let previewTimer, readyPreview;
let nextCanvasFocus;
let previewScroll = 0;
let previewAnchor = null;
let thumbnailTheme;
const thumbnailStyles = new CSSStyleSheet();
const undoStack = [];
const redoStack = [];

const projectPicker = mountProjects(scope,siteId,() => site.name,{
    revision:() => busy ? null : revision,
    error:syncStatus,
    renamed(name,nextRevision) {
        site.name = siteName.value = name;
        savedText = JSON.stringify({...JSON.parse(savedText),name});
        revision = nextRevision;
        syncStatus();
    },
    discard() {
        localReady = false;
        clearTimeout(localTimer);
        removeLocalDrafts();
        allowDiscardingDrafts();
    },
});
let inspectorPanel = 'Block';
const editPalette = byId('builderEditPalette');
const previewTheme = byId('builderPreviewTheme');
const {sync:syncTheme, syncGradientScope} = mountTheme(byId('builderThemeControls'), byId('builderSkin'),
    () => {
        return editPalette.value === 'dark' ? readAppearance(site.appearance).dark : site.theme;
    }, theme => {
        if (editPalette.value !== 'dark') site.theme = theme;
        else {
            site.appearance ??= readAppearance();
            site.appearance.dark = theme;
        }
    }, () => {
        const block = activeBlocks()[selected];
        return !sourceOnly() && block && !['divider','spacer'].includes(block.type) ? block : null;
    }, remember, updatePreview);
editPalette.onchange = syncTheme;
previewTheme.onchange = renderPreview;
const publishing = mountPublishing({site:() => site,page:() => page,remember,changed:updatePreview});

const syncMotion = mountMotionControls({
    list:() => sourceOnly() ? [] : activeBlocks(),
    label:blockLabel,
    selection:() => selected,
    select:index => focusBlock(index,false),
    getDefault:() => site.motion,
    setMotion(override,motion) {
        const target = override ? activeBlocks()[selected] : site;
        const value = override && motion === null ? false : motion ?? undefined;
        if (!target || JSON.stringify(target.motion) === JSON.stringify(value)) return;
        remember();
        if (value === undefined) delete target.motion;
        else target.motion = value;
        syncStatus();
    },
    getStagger:() => readAppearance(site.appearance).motionStagger,
    setStagger(value) {
        const appearance = readAppearance(site.appearance);
        if (appearance.motionStagger === value) return;
        remember();
        site.appearance = {...appearance,motionStagger:value};
        syncStatus();
    },
    preview(single,motion) {
        const animations = activeBlocks().map((block,index) => single
            ? index === selected && motion : blockMotion(block,site.motion));
        previewMotion(preview.contentDocument,animations,Math.max(0,selected),readAppearance(site.appearance).motionStagger,single);
    },
});

function showSourceSelection(open = !byId('builderSourcePanel').hidden) {
    preview.contentDocument?.documentElement.toggleAttribute('data-source-open',open);
}
const syncSource = mountSourceEditor({
    selectedBlock:() => sourceOnly() ? null : activeBlocks()[selected],
    preferBlock:() => !!regionEdit,
    site:() => site,
    currentPage:() => page,
    selectPage,
    label:blockLabel,
    remember,
    changed(layoutChanged) {
        if (layoutChanged) inspect();
        updatePreview();
    },
    opened:showSourceSelection,
});

createIcons({icons:{Inbox, CodeXml, Copy, Folder, Folders, Globe, Play, FileArchive, FileJson, LayoutTemplate, Layers2, ListTree, LogOut, Monitor, Palette, PanelRight, Plus,
    Redo2, RotateCcw, Save, SlidersHorizontal, Smartphone, Sparkles, Trash2, Undo2, Upload, UserRound, WrapText, X}});
startProfile();
startSettingsDrawer();
startProjectNotes();
const tools = byId('tools');
const viewport = matchMedia('(max-width: 760px)');
startSidebarResize(tools);
startEditorSidebars(viewport,
    {panel:tools, toggle:byId('toggleExplorer'), close:byId('hideTools')},
    {panel:byId('inspector'), toggle:byId('toggleInspector'), close:byId('hideInspector')}, () => true);

let confirmedLogout = false;
const logout = byId('logoutForm');
logout.onsubmit = async event => {
    if (confirmedLogout || !hasUnprotectedDraft() && !byId('notesPanel').hasAttribute('data-unsaved')) return;
    event.preventDefault();
    if (await decide('Discard unsaved edits and sign out?', 'Sign out', closeProfile())) {
        confirmedLogout = true;
        allowDiscardingDrafts();
        logout.requestSubmit();
    }
};

function showInspectorPanel(id) {
    inspectorPanel = id;
    for (const key of ['Outline', 'Block', 'Page', 'Layout', 'Theme', 'Motion', 'Publish']) {
        const active = key === id;
        byId('builder' + key + 'Panel').hidden = !active;
        byId('builder' + key + 'Tab').setAttribute('aria-pressed', String(active));
    }
    if (id === 'Motion') syncMotion();
    if (id === 'Theme') syncGradientScope();
    if (id === 'Publish') publishing.sync();
    if (id === 'Layout') syncLayouts();
}
byId('builderOutlineTab').onclick = () => showInspectorPanel('Outline');
byId('builderBlockTab').onclick = () => showInspectorPanel('Block');
byId('builderPageTab').onclick = () => showInspectorPanel('Page');
byId('builderLayoutTab').onclick = () => showInspectorPanel('Layout');
byId('builderThemeTab').onclick = () => showInspectorPanel('Theme');
byId('builderMotionTab').onclick = () => showInspectorPanel('Motion');
byId('builderPublishTab').onclick = () => showInspectorPanel('Publish');

const syncLayouts = mountLayoutControls({
    site:() => site,page:() => page,hasSource:pageHasSource,remember,
    edit:editRegion,
    changed() {
        const wasEditingRegion = !!regionEdit;
        regionEdit = undefined;
        selected = page.blocks.length ? 0 : -1;
        redraw();
        if (wasEditingRegion) showPresets();
        syncStatus();
    },
});

function editRegion(region,shared) {
    const layout = pageLayout(site,page);
    if (!layout) return;
    const owner = shared ? layout : page;
    if (owner.regionSource?.[region] !== undefined) {
        if (regionEdit) selectPage(page.id);
        syncSource.openFile((shared ? 'layouts/' : 'overrides/') + owner.id + '/' + region + '.html');
        return;
    }
    regionEdit = {region,shared,blocks:shared ? layout[region] : page.overrides[region]};
    selected = activeBlocks().length ? 0 : -1;
    previewScroll = 0;
    if (!byId('builderSourcePanel').hidden) byId('builderBlockSource').click();
    showLibrary('builderPresetsTab');
    presetCategory.value = '';
    presetSearch.value = '';
    showPresets();
    if (byId('inspector').hidden) byId('toggleInspector').click();
    showInspectorPanel('Block');
    redraw();
    syncStatus();
    byId('builderDoneLayout').focus({preventScroll:true});
}
byId('builderDoneLayout').onclick = () => {
    selectPage(page.id);
    if (byId('inspector').hidden) byId('toggleInspector').click();
    showInspectorPanel('Layout');
    byId('builderLayoutTab').focus({preventScroll:true});
};

function flushLocalDraft() {
    clearTimeout(localTimer);
    localTimer = undefined;
    if (!localReady) return;
    const current = JSON.stringify(site);
    if (current === lastLocalText || (current === savedText && lastLocalText === undefined)) return;
    if (writeLocalDraft(current,savedText,revision,page.id)) lastLocalText = current;
    else if (!busy) status.textContent = 'Browser storage is unavailable or full. Use Save draft to keep these edits.';
}
function hasUnprotectedDraft() {
    if (!root.hasAttribute('data-unsaved')) return false;
    flushLocalDraft();
    return JSON.stringify(site) !== lastLocalText;
}
protectBuilderDrafts(hasUnprotectedDraft);
window.addEventListener('pagehide',flushLocalDraft);
document.addEventListener('visibilitychange', () => {
    if (document.hidden) flushLocalDraft();
});

function syncStatus(message) {
    const dirty = JSON.stringify(site) !== savedText;
    root.toggleAttribute('data-unsaved', dirty);
    if (localReady && !localTimer) localTimer = setTimeout(flushLocalDraft,800);
    save.disabled = busy || !revision || (!dirty && hasStored);
    status.textContent = message ?? (dirty ? 'Unsaved draft' : 'Draft saved privately');
}

function renderPreview() {
    const appearance = readAppearance(site.appearance);
    const dark = previewTheme.value ? previewTheme.value === 'dark' : appearance.mode === 'dark'
        || (appearance.mode === 'system' && matchMedia('(prefers-color-scheme: dark)').matches);
    const paletteTheme = dark ? appearance.dark : site.theme;
    const {headerRadius,topBarRadius,footerRadius} = appearance;
    const theme = JSON.stringify([paletteTheme,headerRadius,topBarRadius,footerRadius]);
    if (theme !== thumbnailTheme) {
        thumbnailTheme = theme;
        thumbnailStyles.replaceSync(pageStyles(paletteTheme) + `
            :host{overflow:hidden;pointer-events:none}
            .componentPreview{display:flow-root;zoom:.4;padding:18px;--site-header-radius:${headerRadius}px;
                --site-topbar-radius:${topBarRadius}px;--site-footer-radius:${footerRadius}px}
            section{margin:0}.componentSpacer section{border-block:2px dashed var(--border)}.hero{padding:24px}h1{font-size:42px}.contactForm{gap:3px;padding:10px}
            .contactForm :is(input,textarea){padding:0 3px}.contactForm textarea{min-height:2rem}
            .componentPreview img:not(.siteBrand img,.siteFooter img){width:100%;max-height:175px;object-fit:cover}
        `);
    }
    clearTimeout(previewTimer);
    previewTimer = readyPreview = undefined;
    const view = regionEdit ? {...page,contentOnly:true,blocks:activeBlocks()} : page;
    preview.srcdoc = (!regionEdit && sourcePreview(site,page,workspaceMedia,previewTheme.value))
        || pageHtml({...view,site,theme:site.theme,motion:site.motion,previewTheme:previewTheme.value},workspaceMedia,false,false,site.files?.[stylePath]);
}
function pageHasSource(item = page) {
    return Object.hasOwn(site.files ?? {},item.id + '.html');
}
function workspaceMedia(value) {
    const url = value.trim();
    if (Object.hasOwn(site.images ?? {},url)) return site.images[url];
    const asset = libraryMedia(url);
    if (asset) return new URL(asset.src,location.href).href;
    if (/^https:\/\//i.test(url)) return url;
    if (scope === 'account' || !url || /[:?#\\]/.test(url) || url.startsWith('//')) return '';
    try {
        const path = decodeURIComponent(url.replace(/^\.?\//, ''));
        return routeUrl('download', {id:path, preview:'1'});
    } catch { return ''; }
}
preview.onload = () => {
    const doc = preview.contentDocument;
    if (!doc) return;
    doc.addEventListener('submit',event => event.preventDefault());
    const showAnchor = anchor => {
        if (!scrollPreviewAnchor(doc,anchor)) showPreviewMessage(doc,'This section is missing from the draft page.');
    };
    if (previewAnchor !== null) {
        const anchor = previewAnchor;
        previewAnchor = null;
        preview.contentWindow.requestAnimationFrame(() => showAnchor(anchor));
    }
    for (const link of doc.querySelectorAll('main a[href]:has([data-field])')) {
        link.title ||= 'Ctrl or Command-click to follow. Double-click the label to edit.';
    }
    followPreviewLinks(doc,previewRoutes(site),page.id,(id,anchor) => {
        if (id === page.id) showAnchor(anchor);
        else {
            previewAnchor = anchor;
            selectPage(id,true);
        }
    },message => showPreviewMessage(doc,message),!sourceOnly());
    startMenus(doc);
    startForms(doc,true);
    startImageParallax(doc);
    startLazyMedia(doc);
    startThemeSwitch(doc,false);
    const body = doc.querySelector('main');
    if (!body) return;
    for (const button of doc.querySelectorAll('[data-edit-layout]')) {
        button.onclick = () => {
            const region = button.dataset.editLayout;
            editRegion(region,!page.overrides?.[region]);
        };
    }
    if (sourceOnly()) return;
    readyPreview = doc;
    for (const button of body.querySelectorAll('[data-edit-brand]')) {
        button.onclick = event => {
            event.stopPropagation();
            const index = [...body.children].indexOf(button.closest('main > section'));
            if (index < 0) return;
            focusBlock(index);
            showInspectorPanel('Block');
            const brand = settings.querySelector('[data-brand-settings]');
            if (!brand) return;
            brand.parentElement.closest('details').open = brand.open = true;
            brand.querySelector('summary').focus();
        };
    }
    showSourceSelection();
    bindControlPlacement(body,(search,index,placement,slot,themeFirst) => {
        const appearance = readAppearance(site.appearance);
        const themeBeforeSearch = themeFirst ?? appearance.themeBeforeSearch;
        if (search) {
            const config = activeBlocks()[index]?.navigation;
            if (!config || config.searchPosition === placement && config.searchSlot === slot
                && appearance.themeBeforeSearch === themeBeforeSearch) return false;
            remember();
            config.searchPosition = placement;
            config.searchSlot = slot;
            if (themeFirst !== null) site.appearance = {...appearance,themeBeforeSearch};
            const input = settings.querySelector('[data-search-position-control]');
            if (selected === index && input) input.value = placement;
        } else {
            if (appearance.themePlacement === placement && appearance.themeSlot === slot
                && appearance.themeBeforeSearch === themeBeforeSearch) return false;
            remember();
            site.appearance = {...appearance,themePlacement:placement,themeSlot:slot,themeBeforeSearch};
            publishing.sync();
        }
        syncSource(true);
        syncStatus();
        return true;
    });
    bindCanvas(body, {
        select:index => focusBlock(index,false),
        move,
        duplicate(index) {
            nextCanvasFocus = 'Duplicate block';
            insert(structuredClone(activeBlocks()[index]),index + 1,true);
        },
        save(index,trigger) {
            const block = activeBlocks()[index];
            saveComponent(block,blockLabel(block),trigger,imagesForBlock(block,site.images));
        },
        remove:deleteBlock,
        canDuplicate:activeBlocks().length < (regionEdit ? maxRegionBlocks : maxBlocks),
        dragMove(event,index) {
            beginMove(index);
            dragOverCanvas(event,true);
        },
        dragDrop(event) {
            const inCanvas = event.clientX >= 0 && event.clientX <= preview.clientWidth
                && event.clientY >= 0 && event.clientY <= preview.clientHeight;
            if (inCanvas) dropAt(event,previewDrop(event,false,true));
            else endDrag();
        },
        cancelDrag:endDrag,
        editIcon(index,key) {
            openIconOptions(index,key);
            iconPosition.focus();
        },
        edit(index,key,element) {
            clearTimeout(previewTimer);
            previewTimer = undefined;
            const block = activeBlocks()[index];
            const field = inlineField(block,key);
            if (!field) return null;
            remember();
            return (value,multiline) => {
                const limit = field.limit ?? (key.startsWith('menu-') ? 120 : key.startsWith('media-') ? 2000 : 4000);
                value = (multiline ? value : value.replace(/[\r\n]+/g,' ')).slice(0,limit);
                field.target[field.property] = value;
                const input = settings.querySelector('[data-property="' + key + '"]');
                if (selected === index && input) input.value = value;
                if (key.startsWith('menu-')) {
                    const section = body.children[index];
                    for (const label of section.querySelectorAll('[data-field="' + key + '"]')) if (label !== element) label.textContent = value;
                    const summary = settings.querySelector('[data-menu-label="' + key + '"]');
                    if (summary) summary.textContent = value || 'Menu item';
                }
                if (key.startsWith('media-') && field.property === 'heading' && selected === index) {
                    const itemIndex = key.split('-')[1];
                    const summary = settings.querySelector('[data-media-label="' + itemIndex + '"]');
                    if (summary) summary.textContent = (block.type === 'bannerSlider' ? 'Slide ' : 'Item ')
                        + (Number(itemIndex) + 1) + (value ? ' · ' + value : '');
                }
                if (key === 'heading') refreshOutline();
                syncStatus();
                syncSource(true);
                return value;
            };
        },
    });
    preview.contentWindow.scrollTo(0,previewScroll);
    doc.onscroll = () => { previewScroll = preview.contentWindow.scrollY; };
    body.children[selected]?.setAttribute('data-selected','');
    if (nextCanvasFocus) {
        const button = [...(body.children[selected]?.querySelectorAll('[data-block-controls] button') ?? [])]
            .find(item => item.getAttribute('aria-label') === nextCanvasFocus && !item.disabled);
        (button ?? body.children[selected]?.querySelector('[data-block-grip]')
            ?? byId('builderPresent'))?.focus();
        nextCanvasFocus = undefined;
    }
};

function focusBlock(index, openInspector = true) {
    if (selected !== index) {
        selected = index;
        refreshOutline();
        inspect();
    }
    if (openInspector && byId('inspector').hidden) byId('toggleInspector').click();
    if (openInspector && !['Motion','Theme'].includes(inspectorPanel)) showInspectorPanel('Block');
    const doc = preview.contentDocument;
    doc?.querySelector('main > [data-selected]')?.removeAttribute('data-selected');
    doc?.querySelector('main')?.children[index]?.setAttribute('data-selected','');
}

// Each editor reads the current selection even after switching pages or restoring an undo snapshot.
const model = {
    get site() { return site; },
    get page() { return page; },
    get regionEdit() { return regionEdit; },
    get selected() { return selected; },
    get inspectorPanel() { return inspectorPanel; },
};
const { refreshPages } = mountPageTabs({
    model, pageTitle, projectPicker, publishing, remember, save, selectPage, syncSource, syncStatus,
    updatePreview,
});
const { dragOverCanvas, dropAt, endDrag, previewDrop, startDrag, beginMove } = mountDrag({
    model, activeBlocks, canvas, dropLine, insert, move,
    openIconOptions: (...args) => openIconOptions(...args), outline, preview, remember, sourceOnly,
    syncSource, updatePreview,
});
const { inspect, refreshOutline } = mountInspector({
    model, activeBlocks, blockLabel, clearPage, copyLibraryImages, endDrag, focusBlock, outline,
    pageHasSource, preview, remember, scope, settings, showLibrary: (...args) => showLibrary(...args),
    sourceOnly, startDrag, syncGradientScope, syncIconTargets: (...args) => syncIconTargets(...args),
    syncMotion, syncSource, tools, updatePreview,
});
const { iconPosition, openIconOptions, presetCategory, presetSearch, saveComponent, showLibrary,
    showPresets, syncIconTargets } = mountPalette({
    model, activeBlocks, copyLibraryImages, focusBlock, insert, inspect, previewTheme, remember, sourceOnly,
    startDrag, syncSource, thumbnailStyles, tools, updatePreview, url, workspaceMedia,
});
mountExportActions({
    model, previewTheme, syncStatus, workspaceMedia,
});

function selectPage(id, push = false) {
    endDrag();
    const wasEditingRegion = !!regionEdit;
    regionEdit = undefined;
    page = site.pages.find(item => item.id === id) ?? homePage(site);
    previewScroll = 0;
    selected = activeBlocks().length ? 0 : -1;
    const location = new URL(window.location.href);
    if (location.searchParams.get('page') !== page.id) {
        location.searchParams.set('page',page.id);
        if (push) history.pushState(history.state,'',location);
        else history.replaceState(history.state,'',location);
    }
    redraw();
    if (wasEditingRegion) showPresets();
    syncStatus();
}
window.addEventListener('popstate', () => selectPage(new URLSearchParams(location.search).get('page')));

function blockLabel(block) {
    return blocks[block.type].label + (block.heading ? ' · ' + block.heading : '');
}

function redraw() {
    byId('builderLayoutMode').hidden = !regionEdit;
    byId('builderLayoutModeTitle').textContent = regionEdit
        ? 'Editing ' + (regionEdit.shared ? 'shared ' : 'page ') + regionEdit.region : '';
    if (inspectorPanel === 'Layout') syncLayouts();
    siteName.value = site.name;
    pageTitle.value = page.title;
    refreshPages();
    syncTheme();
    publishing.sync();
    refreshOutline();
    inspect();
    renderPreview();
}

// Reuse the bound field only when the edit cannot affect the surrounding markup.
function patchField(block, key) {
    if (!block || previewTimer || !readyPreview || readyPreview !== preview.contentDocument
        || sourceOnly() || regionEdit || block.html != null || activeBlocks()[selected] !== block
        || !['hero','splitHero','columns','heading','text','image','quote'].includes(block.type)
        || !['heading','text','eyebrow','caption','secondHeading','secondText'].includes(key)) return false;
    if ((key === 'heading' || key === 'secondHeading') && readyPreview.querySelector('[data-site-search-index]')) return false;
    const section = readyPreview.querySelector('main')?.children[selected];
    const field = section?.querySelector('[data-field="' + key + '"]');
    if (!field || field.hasAttribute('data-icon-offset') || field.isContentEditable) return false;
    const value = block[key];
    if (field.hasAttribute('data-multiline')) {
        const lines = value.split('\n');
        const fragment = readyPreview.createDocumentFragment();
        lines.forEach((line, index) => {
            if (index) fragment.append(readyPreview.createElement('br'));
            fragment.append(line);
        });
        field.replaceChildren(fragment);
    } else field.textContent = value;
    return true;
}

function updatePreview(block, key) {
    if (patchField(block, key)) {
        if (inspectorPanel === 'Publish') publishing.syncMetrics();
        syncStatus();
        return;
    }
    clearTimeout(previewTimer);
    previewTimer = setTimeout(() => {
        renderPreview();
        if (inspectorPanel === 'Publish') publishing.syncMetrics();
    }, 180);
    syncStatus();
}

function remember() {
    const snapshot = JSON.stringify({site,id:page.id});
    if (undoStack.at(-1) === snapshot) return;
    undoStack.push(snapshot);
    if (undoStack.length > 30) undoStack.shift();
    redoStack.length = 0;
    syncHistory();
}

function syncHistory() {
    undo.disabled = !undoStack.length;
    redo.disabled = !redoStack.length;
}

function restore(from, to) {
    if (!from.length) return;
    const snapshot = from.pop();
    const current = JSON.stringify({site,id:page.id});
    if (snapshot === current) return restore(from, to);
    to.push(current);
    const state = JSON.parse(snapshot);
    site = state.site;
    selectPage(state.id);
    syncHistory();
    syncStatus();
}
undo.onclick = () => { restore(undoStack, redoStack); syncHistory(); };
redo.onclick = () => { restore(redoStack, undoStack); syncHistory(); };
clearPage.onclick = async () => {
    const current = page;
    if (!await confirmRemoval('Delete all components', clearPage) || current !== page || clearPage.disabled) return;
    remember();
    page.blocks = [];
    selectPage(page.id);
    undo.focus({preventScroll:true});
};

function copyLibraryImages(images) {
    if (!images || !Object.keys(images).length) return true;
    const combined = {...site.images,...images};
    if (Object.keys(readProjectImages(combined)).length !== Object.keys(combined).length
        || new Blob([JSON.stringify({...site,images:combined})]).size > 2097152) {
        syncStatus('This project has reached its image library storage limit.');
        return false;
    }
    site.images = combined;
    return true;
}

function insert(block, index, preserveOutline = false, images) {
    if (sourceOnly()) {
        syncStatus('Restore generated source before adding visual blocks.');
        return;
    }
    if (regionEdit && blockRegion(block) !== regionEdit.region) {
        syncStatus('Choose a ' + regionEdit.region + ' component while editing this region.');
        return;
    }
    if (!regionEdit && pageLayout(site,page) && blockRegion(block)) {
        if (byId('inspector').hidden) byId('toggleInspector').click();
        showInspectorPanel('Layout');
        syncStatus('Edit the shared region or create a page override to add this component.');
        return;
    }
    if (activeBlocks().length >= (regionEdit ? maxRegionBlocks : maxBlocks)) {
        syncStatus(regionEdit ? 'This region already contains eight blocks.' : 'This page already contains 80 blocks.');
        return;
    }
    remember();
    if (!copyLibraryImages(images)) return;
    activeBlocks().splice(index, 0, block);
    selected = index;
    redraw();
    if (!preserveOutline || inspectorPanel !== 'Outline') showInspectorPanel('Block');
    syncStatus();
}

function move(index, target, focus) {
    if (sourceOnly() || index === target) return;
    remember();
    const [block] = activeBlocks().splice(index, 1);
    activeBlocks().splice(target, 0, block);
    selected = target;
    nextCanvasFocus = focus;
    redraw();
    if (inspectorPanel !== 'Outline') showInspectorPanel('Block');
    syncStatus();
}

async function deleteBlock(index, trigger) {
    const currentPage = page;
    const editingBlocks = activeBlocks();
    const block = editingBlocks[index];
    if (!block) return;
    const frame = preview.getBoundingClientRect();
    const button = trigger.getBoundingClientRect();
    const point = {x:frame.left + preview.clientLeft + button.left,y:frame.top + preview.clientTop + button.bottom};
    if (!await confirmRemoval('Delete block', trigger, point)) return;
    const position = editingBlocks.indexOf(block);
    if (currentPage !== page || editingBlocks !== activeBlocks() || sourceOnly() || position === -1) return;
    remember();
    activeBlocks().splice(position,1);
    selected = Math.min(position,activeBlocks().length - 1);
    nextCanvasFocus = 'Drag block';
    redraw();
    syncStatus();
}
for (const [input, object, key] of [[pageTitle,() => page,'title'], [siteName,() => site,'name']]) {
    input.onfocus = remember;
    input.oninput = () => {
        object()[key] = input.value;
        refreshPages();
        updatePreview();
    };
}

function setMobile(mobile) {
    canvas.toggleAttribute('data-mobile', mobile);
    byId('builderMobile').setAttribute('aria-pressed', String(mobile));
    byId('builderDesktop').setAttribute('aria-pressed', String(!mobile));
}
byId('builderMobile').onclick = () => setMobile(true);
byId('builderDesktop').onclick = () => setMobile(false);
byId('builderImport').onclick = () => file.click();
file.onchange = async () => {
    const input = file.files[0];
    file.value = '';
    if (!input) return;
    try {
        if (input.size > 4194304) throw new Error('Choose a builder JSON file smaller than 4 MiB.');
        const raw = await input.text();
        const draft = JSON.parse(raw);
        if (draft?.version === 2) {
            const imported = readSite(raw,contextName);
            if (!await decide('Replace all pages and the shared theme with this import?', 'Import site', byId('builderImport'))) return;
            remember();
            site = imported;
            selectPage(homePage(site).id);
        } else {
            const imported = readLayout(raw);
            if (page.blocks.length && !await decide('Replace the current layout with this import?', 'Import layout', byId('builderImport'))) return;
            remember();
            if (!copyLibraryImages(readProjectImages(draft?.images))) return;
            page.title = imported.title;
            if (pageLayout(site,page)) {
                const parts = splitLayoutBlocks(imported.blocks);
                if (parts.header.length > maxRegionBlocks || parts.footer.length > maxRegionBlocks) throw new Error('The imported header or footer exceeds eight blocks.');
                page.blocks = parts.content;
                for (const region of ['header','footer']) if (parts[region].length) (page.overrides ??= {})[region] = parts[region];
            } else page.blocks = imported.blocks;
            if (site.pages.length === 1) {
                site.theme = imported.theme;
                if (imported.motion) site.motion = imported.motion;
                else delete site.motion;
            } else if (imported.motion) {
                for (const block of page.blocks) {
                    if (!Object.hasOwn(block,'motion') && !['divider','spacer'].includes(block.type)) block.motion = imported.motion;
                }
            }
            selectPage(page.id);
        }
    } catch (error) {
        status.textContent = error.message;
    }
};

save.onclick = async () => {
    if (!revision || busy) return;
    const text = JSON.stringify(site);
    busy = true;
    syncStatus('Saving draft…');
    let error;
    try {
        const result = await request(url, {text, revision});
        revision = result.revision;
        hasStored = true;
        savedText = text;
        lastLocalText = null;
        flushLocalDraft();
        await projectPicker.rename(JSON.parse(text).name);
    } catch (failure) {
        error = failure.message;
    } finally {
        busy = false;
        syncStatus(error);
    }
};

let draftError;
let deletedDraft = false;
try {
    const draft = await request(url);
    if (draft.text) site = readSite(draft.text,contextName);
    hasStored = !!draft.text;
    revision = draft.revision;
    savedText = JSON.stringify(site);
} catch (error) {
    draftError = error.message;
    if (siteId && error.status === 410) {
        deletedDraft = true;
        projectPicker.closeDeleted();
    }
}

let recoveredPage;
let recovered = false;
const backup = deletedDraft ? undefined : recoverLocalDraft(savedText);
if (backup) {
    try {
        const local = readSite(backup.text,contextName);
        if (JSON.stringify(local) !== savedText && (!revision || backup.revision === revision
            || await decide('The server draft changed after your browser backup. Restore the browser version for editing?',
                'Restore browser draft',byId('builderStatus')))) {
            site = local;
            recoveredPage = backup.page;
            adoptLocalDraft(backup);
            recovered = true;
        }
    } catch { /* Keep the server draft when browser data cannot be restored. */ }
}
localReady = !deletedDraft;
selectPage(new URLSearchParams(location.search).get('page') ?? recoveredPage);
if (recovered) syncStatus('Restored unsaved edits from this browser');
else if (draftError) syncStatus(draftError + ' You can still export this layout.');
else if (!hasStored) syncStatus('Start editing to create a draft');
root.setAttribute('aria-busy', 'false');
mountFormInbox();
for (const id of ['builderInbox', 'builderImport', 'builderJson', 'builderHtml', 'builderSource', 'builderPresent']) byId(id).disabled = false;
