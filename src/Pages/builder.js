import { mountFormInbox } from './inbox.js';
import { editFooterGroups } from './footerGroups.js';
import { editFooterOptions } from './footerControls.js';
import { ChartBar, CircleHelp, CodeXml, Columns2, Copy, createElement, createIcons, Eye, FileArchive, FileJson,
    FileText, Folder, Folders, Globe, Heading, Image, Inbox, LayoutTemplate, Layers2, ListTree, LogOut, Mail, MapPin, Megaphone, Minus, Monitor, Palette, Play,
    PanelBottom, PanelRight, PanelTop, Phone, Plus, Quote, Redo2, RotateCcw, Save, ShoppingBag, SlidersHorizontal, Smartphone, Sparkles,
    Space, SquareMousePointer, Tags, Trash2, Type, Undo2, Upload, UserRound, WrapText, X } from 'lucide';
import { closeProfile, startProfile } from '../Auth/profile.js';
import { byId, request } from '../Shared/js/api.js';
import { startEditorSidebars } from '../Shared/js/editorSidebars.js';
import { confirmRemoval, decide, hidePanel, showPanel } from '../Shared/js/panels.js';
import { dismissContextMenu } from '../Shared/js/overlay-motion.js';
import { assetUrl, routeUrl } from '../Shared/js/routes.js';
import { allowDiscardingDrafts, protectBuilderDrafts } from '../Shared/js/session.js';
import { downloadCopy } from '../Shared/js/shared.js';
import { startSidebarResize } from '../Shared/js/sidebarResize.js';
import { startSettingsDrawer } from '../Shared/js/systemView.js';
import { startProjectNotes } from '../Storage/project-notes.js';
import { blocks, maxBlocks, newBlock, pageHtml, pageStyles, readLayout, renderBlock } from './layout.js';
import { elementIconCatalog, iconAnimations, iconLabel, iconNode, iconPositions, iconTargets, readIconLayout } from './elementIcons.js';
import { fieldIcon, inlineField, setFieldIcon } from './inlineFields.js';
import { addImageStyleControls } from './imageStyleControls.js';
import { startImageParallax } from './imageStyle.js';
import { startLazyMedia, startThemeSwitch } from './siteFeatures.js';
import { addNavigationControls } from './navigationControls.js';
import { addBlockSpacingControls } from './blockSpacing.js';
import { startMenus } from './navigation.js';
import { followPreviewLinks, scrollPreviewAnchor, showPreviewMessage } from './previewNavigation.js';
import { startForms, deliveryControls } from './formDelivery.js';
import { addFormControls } from './formControls.js';
import { mountProjects, mountSavedComponents } from './savedAssets.js';
import { bindCanvas, bindControlPlacement } from './canvasControls.js';
import { libraryImage, sampleLogos, samplePhotos } from './placeholderImages.js';
import { componentPresets, industries, pageChoices, pagePreset, pageTypes } from './presets.js';
import { previewTemplate, templateCard } from './templatePreview.js';
import { componentCategories, componentCategory } from './componentCategories.js';
import { imagesForBlock, readProjectImages } from './projectImages.js';
import { readIcons, readPresets } from '../Images/libraryStore.js';
import { mediaBlocks } from './media.js';
import { addMediaControls } from './mediaControls.js';
import { adoptLocalDraft, recoverLocalDraft, removeLocalDrafts, writeLocalDraft } from './localDraft.js';
import { mountMotionControls, previewMotion } from './motionControls.js';
import { blockMotion } from './motion.js';
import { mountPublishing } from './publishingControls.js';
import { homePage, previewRoutes, readAppearance } from './publishing.js';
import { maxPages, newSite, pageId, readSite } from './site.js';
import { blockRegion, maxRegionBlocks, pageLayout, pageRegions, splitLayoutBlocks } from './siteLayouts.js';
import { fillLayoutPicker, mountLayoutControls } from './layoutControls.js';
import { exportSite, sourcePreview, stylePath } from './projectFiles.js';
import { mountSourceEditor } from './sourceEditor.js';
import { mountTheme } from './themeControls.js';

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
const pages = byId('builderPages');
const pageMenu = byId('builderPageMenu');
const contextName = byId('builderSiteLabel').textContent;
const siteName = byId('builderSiteName'), pageTitle = byId('builderTitle');
const newPageButton = byId('builderNewPage'), removePage = byId('builderRemovePage');
const pagePicker = byId('builderPagePicker'), pageForm = byId('builderPageForm');
const templates = byId('builderPageTemplates'), industry = byId('builderIndustry'), newTitle = byId('builderPageName');
const labels = {eyebrow:'Eyebrow', heading:'Heading', text:'Text', button:'Button label', url:'URL', alt:'Alternative text', caption:'Caption',
    secondHeading:'Second heading', secondText:'Second text', level:'Heading level', size:'Height', align:'Alignment',
    secondButton:'Second link label', secondUrl:'Second link URL', thirdButton:'Third link label', thirdUrl:'Third link URL',
    email:'Email', phone:'Phone', address:'Address', action:'Form submission URL', mapUrl:'OpenStreetMap embed URL', embedUrl:'Public media URL',
    price:'Price', details:'Product details', sidebarTitle:'Sidebar heading', sidebarText:'Sidebar content', image:'Image path or HTTPS URL', question:'Question'};
const choices = {level:{h2:'Heading 2', h3:'Heading 3', h4:'Heading 4'}, size:{small:'Small', medium:'Medium', large:'Large'},
    align:{left:'Left', center:'Center', right:'Right'}};
const blockIcons = {icon:Sparkles,splitHero:LayoutTemplate,hero:LayoutTemplate, heading:Heading, text:Type, image:Image, button:SquareMousePointer,
    columns:Columns2, quote:Quote, divider:Minus, spacer:Space, header:PanelTop, footer:PanelBottom, cta:Megaphone,
    contact:Phone, form:FileText, newsletter:Mail, map:MapPin, pricing:Tags, product:ShoppingBag, faq:CircleHelp,
    stats:ChartBar};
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
let previewTimer;
let drag;
let iconDropTarget;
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
let draggedPage;
let menuPage;
dismissContextMenu(pageMenu);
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
    const asset = libraryImage(url);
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
            drag = {index};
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

function refreshPages() {
    projectPicker.sync();
    newPageButton.disabled = site.pages.length >= maxPages;
    removePage.disabled = site.pages.length === 1;
    const existing = [...pages.querySelectorAll('button[role=tab]')];
    const sameOrder = existing.length === site.pages.length
        && site.pages.every((item,index) => existing[index].id === 'builder-page-tab-' + item.id);
    const tabs = site.pages.map((item,index) => {
        const button = sameOrder ? existing[index] : document.createElement('button');
        const active = item === page;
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
    byId('builderPageWorkspace').setAttribute('aria-labelledby','builder-page-tab-' + page.id);
    pages.querySelector('[aria-selected=true]')?.scrollIntoView({block:'nearest',inline:'nearest'});
}

function activatePageTab(id) {
    if (page.id !== id || regionEdit) selectPage(id,true);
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
            if (page === item) {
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
    pageMenu.querySelector('[data-page-action="duplicate"]').disabled = site.pages.length >= maxPages;
    pageMenu.querySelector('[data-page-action="delete"]').disabled = site.pages.length <= 1;
    pageMenu.showPopover();
    const box = button.getBoundingClientRect();
    pageMenu.style.left = Math.max(4, Math.min(point?.clientX ?? box.left,innerWidth - pageMenu.offsetWidth - 4)) + 'px';
    pageMenu.style.top = Math.max(4, Math.min(point?.clientY ?? box.bottom,innerHeight - pageMenu.offsetHeight - 4)) + 'px';
    pageMenu.querySelector('button:not(:disabled)')?.focus({preventScroll:true});
}

pageMenu.onclick = event => {
    const action = event.target.closest('[data-page-action]')?.dataset.pageAction;
    if (!action || !menuPage || !site.pages.includes(menuPage.item)) return;
    const {item,button} = menuPage;
    pageMenu.hidePopover();
    if (action === 'duplicate') duplicatePage(item);
    else deletePage(item,button);
};
pageMenu.onkeydown = event => {
    if (event.key === 'Escape') menuPage?.button.focus({preventScroll:true});
};

function duplicatePage(item) {
    if (site.pages.length >= maxPages) return;
    remember();
    const title = (item.title || 'Untitled page').slice(0,115) + ' copy';
    const id = pageId(site,title);
    const copy = {...structuredClone(item),id,title};
    if (copy.seo) copy.seo.slug = '';
    if (Object.hasOwn(site.files ?? {},item.id + '.html')) site.files[id + '.html'] = site.files[item.id + '.html'];
    site.pages.splice(site.pages.indexOf(item) + 1,0,copy);
    activatePageTab(id);
}

function movePage(item,position) {
    const index = site.pages.indexOf(item);
    if (index === -1 || index === position || position < 0 || position >= site.pages.length) return;
    remember();
    site.home = homePage(site).id;
    site.pages.splice(index,1);
    site.pages.splice(position,0,item);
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
    movePage(item,edge - Number(site.pages.indexOf(item) < edge));
};

pages.onkeydown = event => {
    const button = event.target;
    if (!button.matches('[role=tab]')) return;
    const index = [...pages.querySelectorAll('button[role=tab]')].indexOf(button);
    const item = site.pages[index];
    if (event.key === 'F2' || event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) {
        event.preventDefault();
        if (event.key === 'F2') renamePageTab(item,button);
        else showPageMenu(item,button);
        return;
    }
    if (!['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
    event.preventDefault();
    const length = site.pages.length;
    const rtl = getComputedStyle(pages).direction === 'rtl';
    const step = (event.key === 'ArrowLeft' ? -1 : 1) * (rtl ? -1 : 1);
    if (event.altKey && event.key.startsWith('Arrow')) {
        movePage(item,index + step);
        return;
    }
    const next = event.key === 'Home' ? 0 : event.key === 'End' ? length - 1 : (index + step + length) % length;
    activatePageTab(site.pages[next].id);
};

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
    const preview = layout ? {...draft,site,layout,blocks:splitLayoutBlocks(draft.blocks).content} : draft;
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
    fillLayoutPicker(newPageLayout,site,site.defaultLayout,'Standalone (template header and footer)');
    refreshPageTemplates();
    showPanel(pagePicker,newPageButton);
    templates.querySelector('[aria-pressed=true]')?.focus();
};
industry.onchange = refreshPageTemplates;
pageForm.onsubmit = event => {
    event.preventDefault();
    if (site.pages.length >= maxPages || !newTitle.value.trim()) return;
    remember();
    const type = templateType;
    const title = newTitle.value.trim();
    const draft = templatePage(type);
    const id = pageId(site,draft.seo?.noindex ? '404' : title === pageTypes[type] ? type : title);
    const layout = newPageLayout.value;
    site.pages.push({id,title,...(draft.seo ? {seo:draft.seo} : {}),blocks:layout ? splitLayoutBlocks(draft.blocks).content : draft.blocks,...(layout ? {layout} : {})});
    hidePanel(pagePicker);
    selectPage(id,true);
};
removePage.onclick = () => deletePage(page,removePage);
async function deletePage(item,trigger) {
    if (site.pages.length <= 1 || !site.pages.includes(item)) return;
    if (!await confirmRemoval('Delete page', trigger)
        || site.pages.length <= 1 || !site.pages.includes(item)) return;
    remember();
    const index = site.pages.indexOf(item);
    site.pages.splice(index,1);
    if (site.home === item.id) delete site.home;
    if (site.files) delete site.files[item.id + '.html'];
    if (page === item) activatePageTab(site.pages[Math.min(index,site.pages.length-1)].id);
    else {
        refreshPages();
        publishing.sync();
        syncSource(true);
        syncStatus();
        pages.querySelector('[aria-selected=true]')?.focus({preventScroll:true});
    }
}

function blockLabel(block) {
    return blocks[block.type].label + (block.heading ? ' · ' + block.heading : '');
}

function refreshOutline() {
    if (inspectorPanel === 'Motion') syncMotion();
    outline.replaceChildren(...activeBlocks().map((block, index) => {
        const row = document.createElement('li');
        const button = document.createElement('button');
        button.type = 'button';
        const label = document.createElement('span');
        label.textContent = blockLabel(block);
        button.title = label.textContent;
        button.append(createElement(blockIcons[block.type] ?? LayoutTemplate, {'aria-hidden':'true'}), label);
        button.draggable = true;
        button.setAttribute('aria-pressed', String(index === selected));
        button.onclick = () => {
            focusBlock(index,false);
            preview.contentDocument?.querySelector('main')?.children[index]?.scrollIntoView({block:'nearest'});
            outline.children[index]?.firstElementChild.focus();
        };
        button.ondragstart = event => startDrag(event, {index});
        row.append(button);
        row.dataset.index = index;
        return row;
    }));
}

function inspect() {
    syncSource();
    syncGradientScope();
    if (!byId('builderIcons').hidden) syncIconTargets();
    settings.replaceChildren();
    clearPage.disabled = !!regionEdit || pageHasSource() || !page.blocks.length;
    if (sourceOnly()) {
        const hint = document.createElement('p');
        hint.className = 'inspectorHint';
        hint.textContent = 'This page uses its project HTML file. Restore its generated source to resume visual block editing.';
        settings.append(hint);
        return;
    }
    const block = activeBlocks()[selected];
    if (!block) {
        const hint = document.createElement('p');
        hint.className = 'inspectorHint';
        hint.textContent = regionEdit ? 'Choose a ' + regionEdit.region + ' component from the library.' : 'Select a block to edit its properties.';
        settings.append(hint);
        return;
    }
    const heading = document.createElement('h3');
    heading.textContent = blocks[block.type].label;
    settings.append(heading);
    addBlockSpacingControls(settings,block,remember,() => {
        syncSource(true);
        updatePreview();
    });
    const custom = typeof block.html === 'string';
    if (!custom && block.type === 'footer') {
        const refreshFooter = () => {
            syncSource(true);
            updatePreview();
        };
        editFooterOptions(settings,block,remember,refreshFooter,routeUrl('mail'));
        editFooterGroups(settings,block,site.pages,remember,refreshFooter);
    }
    const imageColumns = block.type === 'columns' && block.layout?.startsWith('image-');
    const singleColumn = block.type === 'columns' && (block.layout === 'one-column' || imageColumns);
    const keys = custom ? [] : Object.keys(blocks[block.type].fields).filter(key => {
        if (block.navigation && block.type === 'header') return key === 'heading';
        if (singleColumn && ['secondHeading','secondText'].includes(key)) return false;
        return block.type !== 'columns' || imageColumns || !['image','alt'].includes(key);
    });
    if (custom) {
        const hint = document.createElement('p');
        hint.className = 'inspectorHint';
        hint.textContent = 'Edit this block’s custom markup in the HTML panel.';
        settings.append(hint);
    }
    if (!['divider','spacer'].includes(block.type)) keys.push('align');
    for (const key of keys) {
        const label = document.createElement('label');
        label.className = 'inspectorField';
        const caption = document.createElement('span');
        caption.textContent = (block.type === 'image' && key === 'url') || key === 'image'
            ? (scope === 'account' ? 'HTTPS image URL' : 'Project image path or HTTPS URL') : labels[key];
        if (block.type === 'footer' && key === 'caption') caption.textContent = 'Legal or credit line';
        if (block.type === 'footer' && key === 'image') caption.textContent = 'Brand logo';
        let input;
        if (choices[key]) {
            input = document.createElement('select');
            input.replaceChildren(...Object.entries(choices[key]).map(([value, name]) => new Option(name, value)));
        } else {
            input = document.createElement(['text','secondText','details','sidebarText'].includes(key) ? 'textarea' : 'input');
            input.maxLength = key === 'url' ? 2000 : 4000;
            if (key === 'mapUrl') input.placeholder = 'https://www.openstreetmap.org/export/embed.html?…';
            if (key === 'embedUrl') input.placeholder = {youtubeEmbed:'https://youtu.be/…',instagramEmbed:'https://www.instagram.com/p/…',xEmbed:'https://x.com/…/status/…'}[block.type];
        }
        input.value = block[key];
        input.dataset.property = key;
        input.onfocus = remember;
        input.oninput = () => {
            block[key] = input.value;
            if (key === 'heading') refreshOutline();
            if (key !== 'align') syncSource(true);
            updatePreview();
        };
        label.append(caption, input);
        settings.append(label);
    }
    if (!custom && block.type === 'header') {
        if (block.headerSource) {
            const hint = document.createElement('p');
            hint.className = 'inspectorHint';
            hint.textContent = 'Custom header HTML takes precedence for its section. Restore generated HTML to apply visual settings there.';
            settings.append(hint);
        }
        addNavigationControls(settings,block,remember,() => {
            syncSource(true);
            updatePreview();
        },{storeImages:copyLibraryImages,projectImages:() => site.images ?? {}});
    }
    if (!custom && Object.hasOwn(mediaBlocks,block.type)) {
        addMediaControls(settings,block,remember,() => {
            syncSource(true);
            updatePreview();
        });
    }
    if (!custom && (block.type === 'image' || keys.includes('image'))) {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = 'Choose from image library';
        button.onclick = () => {
            showLibrary('builderImagesTab',block);
            if (tools.hidden) byId('toggleExplorer').click();
            byId('builderImagesTab').focus();
        };
        settings.append(button);
        addImageStyleControls(settings,block,remember,() => {
            syncSource(true);
            updatePreview();
        });
    }
    if (!custom && ['form','newsletter'].includes(block.type)) {
        const refresh = () => {
            syncSource(true);
            updatePreview();
        };
        deliveryControls(settings,block,settings.querySelector('[data-property="action"]').closest('label'),remember,refresh,routeUrl('mail'));
        addFormControls(settings,block,remember,refresh,startDrag,endDrag);
    }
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

function updatePreview() {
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

function startDrag(event, item) {
    drag = item;
    if (item.fieldDrop) event.dataTransfer.setData('application/x-filemagician-field','field');
    else event.dataTransfer.setData('application/x-filemagician-block','block');
    event.dataTransfer.effectAllowed = item.moving || Object.hasOwn(item,'index') ? 'move' : 'copy';
    document.body.dataset.dragging = '';
}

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
        showImageLibrary();
        loadImageLibrary();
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
    content.innerHTML = renderBlock(block,url => assets?.[url] ?? site.images?.[url] ?? '',false,null,'',false);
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
        if (regionEdit && !(regionEdit.region === 'header' ? ['top','menu'].includes(category) : category === 'footer')) continue;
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
                    title:name,blocks:[component],theme:site.theme,site,previewTheme:previewTheme.value,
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
    const block = sourceOnly() ? null : activeBlocks()[selected];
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
const imageGroups = byId('builderImageGroups');
const imageSearch = byId('builderImageSearch');
let editorImages = [];
let imageLibraryRequest = 0;
function showImageLibrary() {
    imageGroups.replaceChildren();
    const filter = imageSearch.value.trim().toLowerCase();
    const items = [
        ...samplePhotos.map(item => ({...item,path:'placeholder:' + item.id})),
        ...sampleLogos.map(item => ({...item,path:'placeholder:' + item.id,category:item.category ?? 'Sample brand logos'})),
        ...editorImages,
    ];
    for (const category of new Set(items.map(item => item.category))) {
        const matches = items.filter(item => item.category === category && item.name.toLowerCase().includes(filter));
        if (!matches.length) continue;
        const grid = libraryGroup(imageGroups,category,category);
        for (const item of matches) {
            const thumbnail = document.createElement('img');
            thumbnail.className = 'builderCardPreview';
            thumbnail.src = item.src;
            thumbnail.alt = '';
            thumbnail.loading = 'lazy';
            thumbnail.draggable = false;
            const create = () => ({...newBlock('image'),url:item.path,alt:item.alt});
            const assets = item.path.startsWith('img/') ? {[item.path]:item.src} : undefined;
            const button = addButton(grid,item.name,create,[thumbnail],() => {
                if (imageTarget === activeBlocks()[selected] && imageTarget) {
                    remember();
                    if (!copyLibraryImages(assets)) return;
                    imageTarget[imageTarget.type === 'image' ? 'url' : 'image'] = item.path;
                    imageTarget.alt = item.alt;
                    inspect();
                    syncSource(true);
                    updatePreview();
                } else insert(create(),activeBlocks().length,false,assets);
            },assets);
            button.setAttribute('aria-label',(imageTarget ? 'Use ' : 'Add ') + item.name.toLowerCase());
            button.title = button.getAttribute('aria-label');
        }
    }
    if (!imageGroups.childElementCount) imageGroups.textContent = 'No matching images.';
}

async function loadImageLibrary() {
    const request = ++imageLibraryRequest;
    const results = await Promise.allSettled([readIcons(),readPresets()]);
    if (request !== imageLibraryRequest) return;
    editorImages = results.flatMap((result,index) => result.status === 'fulfilled' && Array.isArray(result.value)
        ? result.value.flatMap(item => {
            const path = 'img/library-' + item?.id + '.png';
            if (typeof item?.name !== 'string' || !readProjectImages({[path]:item.data})[path]) return [];
            return [{path,name:item.name,alt:item.name,src:item.data,category:['Image Editor icons','Image Editor presets'][index]}];
        }) : []);
    if (!images.hidden) showImageLibrary();
}
imageSearch.oninput = showImageLibrary;

function previewDrop(event, show = false, inFrame = false) {
    const frame = preview.getBoundingClientRect();
    const y = inFrame ? event.clientY : event.clientY - frame.top;
    const blocks = [...(preview.contentDocument?.querySelector('main')?.children ?? [])];
    const index = blocks.findIndex(block => {
        const box = block.getBoundingClientRect();
        return y < box.top + box.height / 2;
    });
    if (show) {
        const edge = index < 0 ? blocks.at(-1)?.getBoundingClientRect().bottom : blocks[index].getBoundingClientRect().top;
        const top = Math.max(frame.top + 2, Math.min(frame.bottom - 2, frame.top + (edge ?? 18)));
        const stage = canvas.getBoundingClientRect();
        dropLine.style.top = top - stage.top + 'px';
        dropLine.style.left = frame.left - stage.left + 'px';
        dropLine.style.width = frame.width + 'px';
        dropLine.hidden = false;
    }
    return index < 0 ? activeBlocks().length : index;
}

function formDropPosition(event) {
    const frame = preview.getBoundingClientRect();
    const y = event.clientY - frame.top;
    const x = event.clientX - frame.left;
    const form = preview.contentDocument?.querySelector('main')?.children[selected]?.querySelector('form.contactForm');
    if (!form) return;
    const box = form.getBoundingClientRect();
    if (x < box.left || x > box.right || y < box.top || y > box.bottom) return;
    const slots = [...form.querySelectorAll('.formFieldSlot')];
    const next = slots.find(slot => {
        const rect = slot.getBoundingClientRect();
        return !slot.hidden && (y < rect.top || (y < rect.bottom && x < rect.left + rect.width / 2));
    });
    const target = (next ?? form.querySelector('button.button')).getBoundingClientRect();
    const stage = canvas.getBoundingClientRect();
    dropLine.style.top = frame.top - stage.top + target.top - 4 + 'px';
    dropLine.style.left = frame.left - stage.left + target.left + 'px';
    dropLine.style.width = target.width + 'px';
    dropLine.hidden = false;
    return next ? slots.indexOf(next) : slots.length;
}

function dragOverCanvas(event, inFrame = false) {
    if (!drag) return;
    event.preventDefault();
    if (drag.fieldDrop) {
        dropLine.hidden = formDropPosition(event) === undefined;
        return;
    }
    if (showIconDropTarget(event,inFrame)) {
        delete canvas.dataset.drop;
        dropLine.hidden = true;
        return;
    }
    canvas.dataset.drop = '';
    const y = inFrame ? event.clientY : event.clientY - preview.getBoundingClientRect().top;
    if (y < 26 || y > preview.clientHeight - 26) preview.contentWindow?.scrollBy(0,y < 26 ? -18 : 18);
    previewDrop(event,true,inFrame);
}

function showIconDropTarget(event, inFrame) {
    iconDropTarget?.removeAttribute('data-icon-drop');
    iconDropTarget = undefined;
    if (!drag?.icon || sourceOnly()) return null;
    const frame = preview.getBoundingClientRect();
    const x = inFrame ? event.clientX : event.clientX - frame.left - preview.clientLeft;
    const y = inFrame ? event.clientY : event.clientY - frame.top - preview.clientTop;
    const hit = preview.contentDocument?.elementFromPoint(x,y);
    const field = hit?.closest('[data-icon-slot]')
        ?? hit?.closest('h1,h2,h3,h4,.button,a,summary')?.querySelector('[data-icon-slot]');
    if (field) {
        iconDropTarget = field;
        field.setAttribute('data-icon-drop','');
    }
    return field;
}

function dropAt(event,index) {
    if (!drag) return;
    event.preventDefault();
    const item = drag;
    endDrag();
    if (item.fieldDrop) return;
    if (Object.hasOwn(item,'index')) move(item.index,index - Number(item.index < index));
    else insert(item.create(),index,false,item.assets);
}

canvas.ondragover = event => dragOverCanvas(event);
canvas.ondragleave = event => {
    if (!canvas.contains(event.relatedTarget)) {
        delete canvas.dataset.drop;
        dropLine.hidden = true;
        iconDropTarget?.removeAttribute('data-icon-drop');
        iconDropTarget = undefined;
    }
};
canvas.ondrop = event => {
    if (drag?.fieldDrop) {
        event.preventDefault();
        const apply = drag.fieldDrop;
        const index = formDropPosition(event);
        endDrag();
        if (index !== undefined) apply(index);
        return;
    }
    const field = showIconDropTarget(event,false);
    const section = field?.closest('main > section');
    if (section) {
        const index = [...section.parentElement.children].indexOf(section);
        event.preventDefault();
        const icon = drag.icon;
        const doc = field.ownerDocument;
        const frame = preview.getBoundingClientRect();
        const x = event.clientX - frame.left - preview.clientLeft;
        const y = event.clientY - frame.top - preview.clientTop;
        const range = doc.createRange();
        range.selectNodeContents(field);
        const point = doc.caretPositionFromPoint?.(x,y);
        const caret = point ? {node:point.offsetNode,offset:point.offset} : doc.caretRangeFromPoint?.(x,y);
        const node = caret?.node ?? caret?.startContainer;
        const count = Array.from(field.textContent).length;
        const rect = field.getBoundingClientRect();
        const progress = (x - rect.left) / Math.max(1,rect.width);
        let offset = Math.max(0,Math.min(count,Math.round(progress * count)));
        if (node && field.contains(node)) {
            range.setEnd(node,caret.offset ?? caret.startOffset);
            offset = Array.from(range.toString()).length;
        }
        endDrag();
        remember();
        const block = activeBlocks()[index], key = field.dataset.field;
        if (setFieldIcon(block,key,icon)) {
            (block.iconLayout ??= {})[key] = readIconLayout({...block.iconLayout?.[key],offset,
                position:offset === 0 ? 'before' : offset >= count ? 'after' : 'inside'});
            openIconOptions(index,key);
            syncSource(true);
            updatePreview();
        }
        return;
    }
    dropAt(event,previewDrop(event));
};
outline.ondragover = event => {
    if (!drag || drag.fieldDrop) return;
    event.preventDefault();
    outline.dataset.drop = '';
};
outline.ondragleave = event => {
    if (!outline.contains(event.relatedTarget)) delete outline.dataset.drop;
};
outline.ondrop = event => {
    const row = event.target.closest('li[data-index]');
    const bounds = row?.getBoundingClientRect();
    dropAt(event,row ? Number(row.dataset.index) + Number(event.clientY > bounds.top + bounds.height / 2) : activeBlocks().length);
};
function endDrag() {
    drag = undefined;
    iconDropTarget?.removeAttribute('data-icon-drop');
    iconDropTarget = undefined;
    dropLine.hidden = true;
    delete document.body.dataset.dragging;
    delete canvas.dataset.drop;
    delete outline.dataset.drop;
}
document.addEventListener('dragend',endDrag);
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
function downloadJson(filename,data) {
    downloadCopy(filename,new Blob([JSON.stringify(data,null,2) + '\n'],{type:'application/json'}));
}
byId('builderJson').onclick = () => {
    const regions = pageRegions(site,page);
    const blocks = [...regions.header,...page.blocks,...regions.footer];
    const images = imagesForBlock(blocks,site.images);
    if (blocks.length > maxBlocks) {
        const layout = pageLayout(site,page);
        downloadJson(page.id + '.json',{version:2,name:site.name,theme:site.theme,motion:site.motion,images:imagesForBlock([layout,page],site.images),
            layouts:[layout],defaultLayout:layout.id,pages:[page]});
        return;
    }
    downloadJson(page.id + '.json',{version:1,title:page.title,blocks,theme:site.theme,motion:site.motion,
        ...(Object.keys(images).length ? {images} : {})});
};
byId('builderSiteJson').onclick = () => downloadJson('site-draft.json',site);
byId('builderHtml').onclick = async event => {
    const button = event.currentTarget;
    button.disabled = true;
    syncStatus('Building site ZIP…');
    try {
        const zip = await exportSite(structuredClone(site),workspaceMedia);
        const name = site.name.toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-|-$/g,'') || 'site';
        downloadCopy(name + '.zip',zip);
        syncStatus();
    } catch (error) {
        syncStatus(error.message);
    } finally {
        button.disabled = false;
    }
};
byId('builderPresent').onclick = () => {
    const absoluteMedia = value => {
        const source = workspaceMedia(value);
        return source ? new URL(source,location.href).href : '';
    };
    const pages = Object.fromEntries(site.pages.map(item => [item.id,{
        title:item.seo?.title || item.title,
        html:sourcePreview(site,item,absoluteMedia,previewTheme.value)
            || pageHtml({...item,site,theme:site.theme,motion:site.motion,previewTheme:previewTheme.value},
                absoluteMedia,true,false,site.files?.[stylePath]),
    }]));
    const script = document.createElement('script');
    script.type = 'module';
    script.src = new URL(assetUrl('js/builder-preview.js'),location.href).href;
    const snapshot = document.createElement('script');
    snapshot.type = 'application/json';
    snapshot.id = 'builderPreviewSite';
    snapshot.textContent = JSON.stringify({initial:page.id,routes:previewRoutes(site),pages}).replaceAll('<','\\u003c');
    const html = pages[page.id].html.replace('<head>', '<head>'
        + '<meta http-equiv="Content-Security-Policy" content="base-uri \'none\'; form-action \'none\'; object-src \'none\'; script-src \'self\'">'
        + '<meta name="referrer" content="no-referrer">' + snapshot.outerHTML + script.outerHTML);
    // Keep the snapshot URL available for the browser's Reload command while the builder is open.
    const url = URL.createObjectURL(new Blob([html],{type:'text/html;charset=utf-8'}));
    window.open(url,'_blank','noopener');
};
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
