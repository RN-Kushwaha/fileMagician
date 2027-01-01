import { imageItemFromUrl, routeUrl, withSettingsState } from '../../../Shared/Scripts/routes.js';
/**
 * Keep a Fabric scene in original image coordinates. Crops move the artboard
 * without cutting away layer data. Only raster exports flatten the scene.
 */
import { preference } from '../../../Shared/Scripts/preferences.js';
import { matchesShortcut, shortcutAction } from '../../../Shared/Scripts/keybindings.js';
import { createIcons, UserRound, FolderPlus, ImagePlus, LogOut, Pipette, Plus, X, Layers2, SlidersHorizontal,
    Scaling, Wrench, Download, Type, Shapes, Stamp, LayoutTemplate, FileCode, ImageDown, ListChecks, BookmarkPlus,
    RectangleHorizontal, Square, Circle, Heart, Diamond, Triangle, Hexagon, Star } from 'lucide';
import { Canvas, InteractiveFabricObject, Rect, IText, util } from 'fabric';
import { byId, fail, notify, request, setStatusDetails, statusSeparator } from '../../../Shared/Scripts/api.js';
import { closeProfile, startProfile } from '../../Auth/Scripts/profile.js';
import { startUpdates } from '../../../Shared/Scripts/updates.js';
import { allowDiscardingDrafts } from '../../../Shared/Scripts/session.js';
import { startSettingsDrawer } from '../../../Shared/Scripts/systemView.js';
import { startProjectNotes } from '../../Notes/Scripts/project-notes.js';
import { startSidebarResize } from '../../../Shared/Scripts/sidebarResize.js';
import { startEditorSidebars } from '../../../Shared/Scripts/editorSidebars.js';
import { startLayersResize } from './canvas/layersResize.js';
import { downloadCopy, saveCopy } from '../../../Shared/Scripts/shared.js';
import { decide, hidePanel, showPanel } from '../../../Shared/Scripts/panels.js';
import { enableOptimization } from './tools/optimize.js';
import { dimensions, raster, readSvg, restoreProject, serialize, applyEffects, lock, groupAsset, sceneUsage, PROJECT_LAYER_LIMIT } from './project.js';
import { rasterTarget } from './tools/grade.js';
import { setupGradePanel } from './tools/gradePanel.js';
import { setupReplaceColorPanel } from './tools/replaceColorPanel.js';
import { enableTools } from './tools/tools.js';
import { setupLibrary } from './library/library.js';
import { capturePreset } from './library/customPresets.js';
import { clipSvg, isShapedCrop, MAX_CROP_MASKS, paths as cropPaths, readCropMasks } from './tools/cropMasks.js';
import { setupCropSelection } from './tools/cropSelection.js';
import { renewConnectorIds, updateConnectors } from './canvas/connectors.js';

let id = imageItemFromUrl();
let directory = id?.includes('/') ? id.slice(0,id.lastIndexOf('/')) : '/';
const fileName = id?.split('/').pop() || 'image';
let base = fileName.replace(/(?:\.fm)?\.[^.]+$/i,'');
const readOnly = document.body.dataset.workspaceReadonly === '1';
const area = byId('canvasArea');
const tools = byId('tools');
const inspector = byId('inspector');
const toolToggle = byId('toggleExplorer');
const inspectorToggle = byId('toggleInspector');
// These controls use CSS-pixel sizes. Fabric scales the backing canvases for the display.
Object.assign(InteractiveFabricObject.ownDefaults, {
    cornerSize: 8,
    touchCornerSize: 24,
    cornerStyle: 'rect',
    transparentCorners: false,
    cornerColor: '#ffffff',
    cornerStrokeColor: '#2863cc',
    borderColor: '#3979ef',
    borderScaleFactor: 1,
    padding: 2,
});
const canvas = new Canvas('artboard', {preserveObjectStacking:true});
const mobile = matchMedia('(max-width:760px)');
const undo = [], redo = [];
let width, height, revision, mime, mode, saved, current;
let cropMasks = [];
let busy = false;
const libraryAddButton = byId('libraryAdd');
const libraryAddMenu = byId('libraryAddMenu');
const textComposer = byId('textComposer');
const syncGrade = setupGradePanel(canvas,commit);
let reopenInspectorAfterPick = false;
const colorReplacement = setupReplaceColorPanel(canvas, {
    commit,
    onPick(picking) {
        if (picking) {
            reopenInspectorAfterPick = mobile.matches && !inspector.hidden;
            if (reopenInspectorAfterPick) setSidebar(inspector,inspectorToggle,false);
        } else if (reopenInspectorAfterPick) {
            reopenInspectorAfterPick = false;
            setSidebar(inspector,inspectorToggle,true);
        }
    },
});
const {sync, pencil, showInspector, preserveSelection, addShape, copyLayers, pasteLayers, canPaste, setSelection} = enableTools(canvas, {
    commit, selectMode, add, task, size:() => ({width,height}),
    openInspector() {
        if (inspector.hidden) inspectorToggle.click();
        document.querySelector('[data-inspector="properties"]').focus({preventScroll:true});
    },
    syncGrade() {
        syncGrade();
        colorReplacement.sync();
    },
    onTextAdded() {
        byId('caption').value = '';
        closeTextComposer(true);
    },
});
const {importIcon, addPreset} = setupLibrary({add, addShape, size:() => ({width,height}), onCategory:setLibraryCategory});
createIcons({icons:{UserRound, FolderPlus, ImagePlus, LogOut, Pipette, Plus, X, Layers2, SlidersHorizontal,
    Scaling, Wrench, Download, Type, Shapes, Stamp, LayoutTemplate, FileCode, ImageDown, ListChecks, BookmarkPlus,
    RectangleHorizontal, Square, Circle, Heart, Diamond, Triangle, Hexagon, Star}});
startProfile();
startUpdates();
startSettingsDrawer();
startProjectNotes();
startSidebarResize(tools);
startLayersResize(byId('inspectorLayers'), byId('layersGrip'));

const presetForm = byId('libraryPresetForm');
const inspectorPresetParent = presetForm.parentElement;
const presetName = byId('libraryPresetName');
let pendingPreset;
function closePresetForm() {
    const trigger = pendingPreset?.trigger;
    presetForm.hidden = true;
    pendingPreset = undefined;
    trigger?.focus({preventScroll:true});
}
function openPresetForm(type, trigger) {
    const selection = new Set(canvas.getActiveObjects());
    const objects = canvas.getObjects().filter(object => selection.has(object));
    try {
        const prepare = capturePreset(objects,{width,height},type);
        if (type === 'text') {
            if (tools.hidden) toolToggle.click();
            closeTextComposer();
            textComposer.after(presetForm);
        } else {
            showInspector('properties');
            if (inspector.hidden) inspectorToggle.click();
            inspectorPresetParent.append(presetForm);
        }
        const fallback = type === 'text' ? libraryAddButton : byId('saveComponentPreset');
        pendingPreset = {prepare,type,trigger:trigger.getClientRects().length ? trigger : fallback};
        byId('libraryPresetTitle').textContent = type === 'text' ? 'Save text style' : 'Save component';
        presetName.value = objects.length === 1 ? objects[0].label || '' : '';
        presetForm.hidden = false;
        presetName.focus();
        presetName.select();
    } catch (error) { fail(error); }
}
for (const [id,type] of [['saveTextPreset','text'],['saveComponentPreset','components']]) {
    const trigger = byId(id);
    trigger.onclick = () => openPresetForm(type,trigger);
}
byId('cancelLibraryPreset').onclick = closePresetForm;
presetForm.onkeydown = event => {
    if (event.key === 'Escape') {
        event.stopPropagation();
        closePresetForm();
    }
};
presetForm.onsubmit = async event => {
    event.preventDefault();
    if (!pendingPreset) return;
    const name = presetName.value.trim();
    if (!name) {
        presetName.focus();
        return notify('Enter a preset name.',true);
    }
    const {prepare,type} = pendingPreset;
    let savedPreset = false;
    await task(async () => {
        await addPreset(name,type,await prepare());
        savedPreset = true;
    });
    if (savedPreset) closePresetForm();
    else if (!presetForm.hidden) presetName.focus();
};

const logout = byId('logoutForm');
let confirmedLogout = false;
logout.onsubmit = async event => {
    if (confirmedLogout || !document.body.hasAttribute('data-unsaved') && !byId('notesPanel').hasAttribute('data-unsaved')) return;
    event.preventDefault();
    if (await decide('Discard unsaved edits and sign out?', 'Sign out', closeProfile())) {
        confirmedLogout = true;
        allowDiscardingDrafts();
        logout.requestSubmit();
    }
};

const setSidebar = startEditorSidebars(mobile,
    {panel:tools, toggle:toolToggle, close:byId('hideTools')},
    {panel:inspector, toggle:inspectorToggle, close:byId('hideInspector')},
    () => preference('image.openTools','true') === 'true',
    () => libraryAddMenu.hidePopover());

function closeTextComposer(restoreFocus = false) {
    textComposer.hidden = true;
    if (libraryCategory === 'text') libraryAddButton.setAttribute('aria-expanded','false');
    if (restoreFocus && !tools.hidden) libraryAddButton.focus({preventScroll:true});
}
function openTextComposer() {
    if (tools.hidden) toolToggle.click();
    if (libraryCategory !== 'text') document.querySelector('[data-library="text"]').click();
    textComposer.hidden = false;
    libraryAddButton.setAttribute('aria-expanded','true');
    byId('caption').focus();
}
function textShortcut(id) {
    if (textComposer.hidden || tools.hidden) openTextComposer();
    else textComposer.requestSubmit(byId(id));
}
byId('cancelTextComposer').onclick = () => closeTextComposer(true);
textComposer.onkeydown = event => {
    if (event.key !== 'Escape') return;
    event.preventDefault();
    closeTextComposer(true);
};
const libraryActions = {
    shapes:{label:'Add SVG shape', run:() => byId('svgFile').click()},
    icons:{label:'Add icon or image', popover:true},
    text:{label:'Add text', run:() => {
        if (textComposer.hidden) openTextComposer();
        else closeTextComposer(true);
    }},
    components:{label:'Save selection as component', run:() => openPresetForm('components',libraryAddButton)},
};
let libraryCategory = 'shapes';
function setLibraryCategory(category) {
    libraryCategory = category;
    closeTextComposer();
    if (category === 'text') libraryAddButton.setAttribute('aria-controls','textComposer');
    else {
        libraryAddButton.removeAttribute('aria-controls');
        libraryAddButton.removeAttribute('aria-expanded');
    }
    const {label,popover} = libraryActions[category];
    libraryAddMenu.hidePopover();
    libraryAddButton.setAttribute('aria-label',label);
    libraryAddButton.title = label;
    if (popover) libraryAddButton.setAttribute('popovertarget','libraryAddMenu');
    else libraryAddButton.removeAttribute('popovertarget');
}
libraryAddButton.onclick = () => libraryActions[libraryCategory].run?.();
libraryAddMenu.addEventListener('beforetoggle', event => {
    if (event.newState !== 'open') return;
    const anchor = libraryAddButton.getBoundingClientRect();
    const width = Math.min(200,innerWidth - 16);
    libraryAddMenu.style.top = anchor.bottom + 4 + 'px';
    libraryAddMenu.style.left = Math.max(8,anchor.right - width) + 'px';
});
libraryAddMenu.onclick = event => {
    const field = event.target.closest('[data-library-file]')?.dataset.libraryFile;
    if (!field) return;
    libraryAddMenu.hidePopover();
    byId(field).click();
};

let zoomFactor = 1, zoomInitialized = false;
function fit() {
    if (!width || !area.clientWidth) return;
    const zoom = Math.min(area.clientWidth / width, area.clientHeight / height, 2) * zoomFactor;
    if (!zoom) return;
    if (preference('image.zoom','fit') === '100' && !zoomInitialized) {
        zoomFactor = 1 / Math.min(area.clientWidth / width, area.clientHeight / height, 2);
        zoomInitialized = true;
        return fit();
    }
    zoomInitialized = true;
    canvas.setDimensions({width:Math.round(width*zoom), height:Math.round(height*zoom)});
    canvas.setViewportTransform([zoom,0,0,zoom,0,0]);
    byId('zoomLevel').textContent = Math.round(zoom * 100) + '%';
}
new ResizeObserver(fit).observe(area);
byId('zoomIn').onclick = () => { zoomFactor = Math.min(zoomFactor * 1.25, 8); fit(); };
byId('zoomOut').onclick = () => { zoomFactor = Math.max(zoomFactor / 1.25, 0.2); fit(); };
byId('zoomFit').onclick = () => { zoomFactor = 1; fit(); };

function snapshot() {
    const previous = canvas.viewportTransform;
    canvas.setViewportTransform([1,0,0,1,0,0]);
    try { return canvas.toCanvasElement(1,{width,height}); }
    finally { canvas.setViewportTransform(previous); }
}

canvas.on('before:render', ({ctx}) => {
    updateConnectors(canvas);
    if (!cropMasks.length) return;
    const previous = ctx.getTransform();
    ctx.save();
    ctx.transform(...canvas.viewportTransform);
    const viewport = ctx.getTransform();
    for (const {shape, matrix} of cropMasks) {
        ctx.setTransform(viewport);
        ctx.transform(...matrix);
        ctx.clip(cropPaths[shape]);
    }
    ctx.setTransform(previous);
});
canvas.on('after:render', ({ctx}) => {
    if (cropMasks.length) ctx.restore();
});

function imageStatus(text) {
    setStatusDetails(text);
}

function selectMode(next = 'select', {keepSidebars = false} = {}) {
    colorReplacement.stopPicking();
    const brushChanged = (mode === 'draw') !== (next === 'draw');
    if (mode === 'crop' || next === 'crop') cropSelection.reset();
    mode = next;
    canvas.isDrawingMode = mode === 'draw';
    canvas.selection = mode === 'select';
    canvas.skipTargetFind = !canvas.selection;
    canvas.defaultCursor = mode === 'crop' ? 'crosshair' : 'default';
    byId('cropSettings').hidden = mode !== 'crop';
    byId('brushSettings').hidden = mode === 'crop';
    byId('brushPresets').hidden = mode !== 'draw';
    if (mode === 'draw') pencil();
    if (mode === 'crop' || mode === 'draw') showToolSettings();
    if (mode !== 'select') canvas.discardActiveObject();
    for (const key of ['selectTool','draw','crop']) {
        const selected = key === (mode === 'select' ? 'selectTool' : mode);
        byId(key).classList.toggle('active',selected);
        byId(key).setAttribute('aria-pressed',String(selected));
    }
    const hint = mode === 'crop' ? 'Drag to select or adjust' + statusSeparator + 'Enter to apply' + statusSeparator + 'Esc to cancel'
        : mode === 'draw' ? 'Drag to draw' + statusSeparator + 'Esc to finish'
        : 'Shift-click to select layers' + statusSeparator + 'Double-click text to edit';
    imageStatus(width + ' × ' + height + ' px' + statusSeparator + hint);
    if (mobile.matches && !keepSidebars) {
        setSidebar(tools, toolToggle, false);
        setSidebar(inspector, inspectorToggle, false);
    }
    if (brushChanged) sync();
    canvas.requestRenderAll();
}

function project() {
    // A multi-selection stores temporary relative coordinates on its children.
    const active = canvas.getActiveObject();
    if (active?.type === 'activeselection') canvas.discardActiveObject();
    updateConnectors(canvas);
    return {format:'fileMagician-1',width,height,layers:canvas.getObjects().map(serialize),
        ...(cropMasks.length ? {cropMasks} : {})};
}
function status() {
    byId('undo').disabled = !undo.length;
    byId('redo').disabled = !redo.length;
    const unsaved = saved !== current;
    document.body.toggleAttribute('data-unsaved', unsaved);
    byId('editStatus').textContent = unsaved ? 'Unsaved edits' : '';
    syncSaveLabel();
    canvas.requestRenderAll();
    sync();
}
function commit() {
    if (busy) return;
    if (current) undo.push(current);
    if (undo.length > 20) undo.shift();
    redo.length = 0;
    current = project();
    status();
}
function install(scene, objects) {
    const masks = readCropMasks(scene.cropMasks);
    canvas.discardActiveObject();
    canvas.clear();
    cropMasks = masks;
    width = scene.width;
    height = scene.height;
    syncCanvasSize();
    canvas.add(...objects);
    selectMode();
    fit();
}
async function restore(from, to) {
    if (busy || !from.length) return;
    const state = from.at(-1);
    await task(async () => {
        const objects = await restoreProject(state);
        install(state, objects);
        to.push(current);
        current = from.pop();
        status();
    });
}

async function task(work) {
    if (busy) return;
    busy = true;
    document.querySelector('.studioBody').inert = true;
    document.querySelector('.studioBar').inert = true;
    byId('zoomControls').inert = true;
    try { return await work(); }
    catch (error) { fail(error); }
    finally {
        document.querySelector('.studioBody').inert = false;
        document.querySelector('.studioBar').inert = false;
        byId('zoomControls').inert = false;
        busy = false;
    }
}

function add(objects, {selectCopies = false} = {}) {
    const {layers,pixels} = sceneUsage([...canvas.getObjects(), ...objects]);
    if (layers > PROJECT_LAYER_LIMIT || pixels > 32000000) {
        notify('Limit of 500 layers or 32 megapixels of images reached.',true);
        return false;
    }
    renewConnectorIds(objects);
    selectMode('select', {keepSidebars:selectCopies});
    canvas.discardActiveObject();
    canvas.add(...objects);
    if (objects.length === 1) canvas.setActiveObject(objects[0]);
    commit();
    if (selectCopies && objects.length > 1) setSelection(objects);
    return true;
}
canvas.on('object:modified',commit);
canvas.on('path:created',({path}) => {
    path.label = byId('brush').value;
    if (sceneUsage(canvas.getObjects()).layers > PROJECT_LAYER_LIMIT) { canvas.remove(path); notify('Layer limit reached.',true); return; }
    commit();
});

function transform(matrix, w, h, mask) {
    selectMode('select', {keepSidebars:true});
    canvas.discardActiveObject();
    for (const object of canvas.getObjects()) {
        util.addTransformToObject(object,matrix);
        object.setCoords();
    }
    cropMasks = cropMasks.map(({shape, matrix:previous}) => ({shape, matrix:util.multiplyTransformMatrices(matrix, previous)}));
    if (mask) cropMasks.push(mask);
    width = w;
    height = h;
    syncCanvasSize();
    fit();
    selectMode('select', {keepSidebars:true});
    commit();
}

const canvasWidth = byId('canvasWidth');
const canvasHeight = byId('canvasHeight');
const canvasAspect = byId('canvasAspect');
function syncCanvasSize() {
    canvasWidth.value = width;
    canvasHeight.value = height;
}
function linkCanvasSize(input, other, ratio) {
    if (canvasAspect.checked && input.validity.valid) {
        other.value = Math.max(1,Math.round(input.valueAsNumber * ratio));
    }
}
canvasWidth.oninput = () => linkCanvasSize(canvasWidth,canvasHeight,height/width);
canvasHeight.oninput = () => linkCanvasSize(canvasHeight,canvasWidth,width/height);
canvasAspect.onchange = () => linkCanvasSize(canvasWidth,canvasHeight,height/width);
byId('canvasResize').onsubmit = event => {
    event.preventDefault();
    const w = canvasWidth.valueAsNumber;
    const h = canvasHeight.valueAsNumber;
    if (w === width && h === height) return;
    try { dimensions(w,h); }
    catch (error) { return fail(error); }
    transform([w/width,0,0,h/height,0,0],w,h);
};

byId('selectTool').onclick = () => selectMode();
byId('rotate').onclick = () => transform([0,1,-1,0,height,0],height,width);
byId('flip').onclick = () => transform([-1,0,0,1,width,0],width,height);
byId('flipVertical').onclick = () => transform([1,0,0,-1,0,height],width,height);
byId('undo').onclick = () => restore(undo,redo);
byId('redo').onclick = () => restore(redo,undo);
function showToolSettings() {
    if (inspector.hidden) inspectorToggle.click();
    showInspector('tools');
}
for (const tool of ['crop', 'draw']) byId(tool).onclick = () => {
    if (mode === tool) showToolSettings();
    else selectMode(tool, {keepSidebars:true});
};

const cropSelection = setupCropSelection(canvas, {
    active:() => mode === 'crop',
    size:() => ({width,height}),
    apply({left,top,w,h}, shape) {
        const shaped = isShapedCrop(shape);
        if (shaped && cropMasks.length >= MAX_CROP_MASKS) {
            return notify('This image already has 16 shape crops. Undo a crop before adding another.', true);
        }
        transform([1,0,0,1,-left,-top], w,h, shaped ? {shape, matrix:[w,0,0,h,0,0]} : undefined);
        focusCropTool();
    },
    cancel() {
        selectMode('select', {keepSidebars:true});
        focusCropTool();
    },
});
function focusCropTool() {
    byId('crop').focus({preventScroll:true});
}

byId('filter').onchange = event => {
    const name = event.target.value;
    event.target.value = '';
    if (!name) return;
    const target = rasterTarget(canvas);
    if (!target) return notify('Select a raster image first.',true);
    const names = name === 'Reset' ? [] : [...(target.effects || []),name];
    if (names.length > 12) return notify('Reset filters before adding more.',true);
    applyEffects(target,names);
    commit();
};

document.addEventListener('keydown', event => {
    if (busy || !width || event.defaultPrevented || event.target.closest('.drawer, [role="dialog"], :popover-open')) return;
    if (mode === 'crop' && !event.ctrlKey && !event.metaKey && !event.altKey && cropSelection.handleKey(event)) {
        event.preventDefault();
        event.stopPropagation();
        return;
    }
    const editing = canvas.getActiveObject();
    if (editing?.isEditing) {
        if (!(event.ctrlKey || event.metaKey || event.altKey) || !matchesShortcut(event, 'imageSave')) return;
        event.preventDefault(); event.stopPropagation();
        editing.exitEditing();
        byId('saveImage').click();
        return;
    }
    const typing = !!event.target.closest('input,select,textarea,[contenteditable]:not([contenteditable="false"])');
    if (event.key === 'Escape' && event.target.closest('#textComposer')) return;
    if (!typing && event.key === 'Escape') selectMode();
    const actions = {
        imageUndo:'undo', imageRedo:'redo', imageDelete:'removeLayer', imageSave:'saveImage',
        imageDownload:'download', imageSelect:'selectTool', imageCrop:'crop', imageDraw:'draw',
        imageRotate:'rotate', imageFlipHorizontal:'flip', imageFlipVertical:'flipVertical',
        imageZoomIn:'zoomIn', imageZoomOut:'zoomOut', imageZoomFit:'zoomFit',
        imageDuplicate:'duplicate', imageRaise:'raise', imageLower:'lower', imageTools:'toggleExplorer',
        imageGroup:'groupLayers', imageUngroup:'ungroup', imageCopy:copyLayers, imagePaste:pasteLayers,
        imageText:() => textShortcut('addText'), imageWatermark:() => textShortcut('watermark'),
        imageOptimize:'optimize', imageSaveProject:'saveProject',
        imageRectangle:() => addShape('Rectangle'), imageEllipse:() => addShape('Ellipse'),
        imageTriangle:() => addShape('Triangle'), imageLine:() => addShape('Line'), imageArrow:() => addShape('Arrow'),
    };
    const eligible = Object.keys(actions).filter(key => !typing || (key === 'imageSave' && (event.ctrlKey || event.metaKey || event.altKey)));
    const id = shortcutAction(event, eligible);
    if (!id) return;
    if (id === 'imageCopy' && (!canvas.getActiveObjects().length || !getSelection()?.isCollapsed)) return;
    if (id === 'imagePaste' && !canPaste()) return;
    event.preventDefault(); event.stopPropagation();
    const action = actions[id];
    if (typeof action === 'function') action();
    else byId(action)?.click();
}, true);

function projectBlob() {
    return new Blob([JSON.stringify(preserveSelection(project))],{type:'application/json'});
}
function savedScene() {
    const scene = projectBlob();
    if (scene.size > 16777216) throw new Error('Editable layers exceed 16 MiB. Download a project copy to keep them.');
    return scene;
}
byId('downloadProject').onclick = () => downloadCopy(base + '.fm.json',projectBlob());
byId('saveProject').onclick = () => task(async () => {
    const blob = projectBlob();
    if (blob.size > 16777216) throw new Error('Project exceeds 16 MiB. Download a local project instead.');
    const copy = await saveCopy(directory,base + '.fm.json',blob);
    saved = current;
    status();
    notify(copy.staged ? 'Staged ' + copy.name + ' in the Publish queue.' : 'Saved ' + copy.name);
});
function snapshotBlob() {
    const output = snapshot();
    try { return new Promise(resolve => output.toBlob(resolve, 'image/png')); }
    finally { output.width = output.height = 0; }
}
byId('download').onclick = async () => {
    const name = base + '.png';
    try {
        const blob = await snapshotBlob();
        if (!blob) throw new Error('PNG could not be encoded.');
        downloadCopy(name, blob);
    } catch (error) { fail(error); }
};
byId('exportSvg').onclick = () => {
    const svg = canvas.toSVG({suppressPreamble:true,width:String(width),height:String(height),viewBox:{x:0,y:0,width,height}});
    downloadCopy(base + '.svg',new Blob([clipSvg(svg, cropMasks)],{type:'image/svg+xml'}));
};

const saveImage = byId('saveImage');
function needsPngCopy() { return !id || (mime === 'image/jpeg' && cropMasks.length > 0); }
function syncSaveLabel() {
    const copy = needsPngCopy();
    const label = copy ? 'Save PNG to workspace' : 'Save image';
    if (saveImage.getAttribute('aria-label') === label) return;
    saveImage.textContent = copy ? 'Save PNG as…' : 'Save';
    saveImage.setAttribute('aria-label', label);
    saveImage.title = label;
}
const newCanvasButton = byId('newCanvas');
const newCanvasPanel = byId('newCanvasPanel');
const newCanvasForm = byId('newCanvasForm');
const newCanvasError = byId('newCanvasError');
const saveCanvasPanel = byId('saveCanvasPanel');
const saveCanvasForm = byId('saveCanvasForm');
const saveCanvasError = byId('saveCanvasError');
const newCanvasFields = newCanvasForm.elements;
const saveCanvasFields = saveCanvasForm.elements;
const backgroundPanel = byId('canvasBackgroundPanel');
const backgroundForm = byId('canvasBackgroundForm');
const backgroundButton = byId('editCanvasBackground');
const backgroundColors = {transparent:null, white:'#ffffff', dark:'#202632'};
for (const form of [newCanvasForm, backgroundForm]) {
    const {color, background} = form.elements;
    color.onclick = color.oninput = () => { background.value = 'custom'; };
}
function backgroundColor(fields) {
    return fields.background.value === 'custom' ? fields.color.value : backgroundColors[fields.background.value];
}
function backgroundLayer(w, h, fill) {
    const layer = new Rect({left:0, top:0, originX:'left', originY:'top', width:w, height:h,
        fill, strokeWidth:0, label:'Background', canvasBackground:true});
    lock(layer, true);
    return layer;
}
function getCanvasBackground() {
    return canvas.getObjects().find(layer => layer instanceof Rect
        && (layer.canvasBackground || (layer.label === 'Background' && layer.locked)));
}
backgroundButton.onclick = () => {
    if (backgroundPanel.hasAttribute('open')) { hidePanel(backgroundPanel); return; }
    const fields = backgroundForm.elements;
    const fill = getCanvasBackground()?.fill ?? null;
    const preset = Object.keys(backgroundColors).find(name => backgroundColors[name] === fill);
    fields.background.value = preset ?? 'custom';
    if (!preset) fields.color.value = fill;
    showPanel(backgroundPanel, backgroundButton);
    fields.background[0].focus();
};
backgroundForm.onsubmit = event => {
    event.preventDefault();
    const existing = getCanvasBackground();
    const fill = backgroundColor(backgroundForm.elements);
    if (!existing && fill && sceneUsage(canvas.getObjects()).layers >= PROJECT_LAYER_LIMIT) {
        notify('Layer limit reached. Remove a layer before adding a solid background.', true);
        return;
    }
    if ((existing?.fill ?? null) !== fill || (existing && existing !== canvas.item(0))) {
        if (existing) canvas.remove(existing);
        if (fill) canvas.insertAt(0, backgroundLayer(width, height, fill));
        preserveSelection(commit);
    }
    hidePanel(backgroundPanel);
};

newCanvasButton.onclick = () => {
    if (id) {
        window.open(routeUrl('imageNew'), '_blank', 'noopener');
        return;
    }
    if (newCanvasPanel.hasAttribute('open')) { hidePanel(newCanvasPanel); return; }
    newCanvasError.hidden = true;
    showPanel(newCanvasPanel, newCanvasButton);
    newCanvasFields.width.focus();
};
newCanvasForm.onsubmit = async event => {
    event.preventDefault();
    const w = newCanvasFields.width.valueAsNumber;
    const h = newCanvasFields.height.valueAsNumber;
    try { dimensions(w, h); }
    catch (error) {
        newCanvasError.textContent = error.message;
        newCanvasError.hidden = false;
        return;
    }
    if (document.body.hasAttribute('data-unsaved')
        && !await decide('Discard the unsaved canvas?', 'Create new canvas', event.submitter)) return;
    createCanvas(w,h,backgroundColor(newCanvasFields),newCanvasFields.label.checked);
    hidePanel(newCanvasPanel);
};

function createCanvas(w,h,color,dimensionLabel = false) {
    const objects = [];
    if (color) objects.push(backgroundLayer(w, h, color));
    if (dimensionLabel) {
        const light = !color || [1,3,5].reduce((sum, index) => sum + parseInt(color.slice(index,index+2),16),0) > 430;
        objects.push(new IText(w + ' × ' + h, {left:w/2, top:h/2, originX:'center', originY:'center',
            fontFamily:'Arial', fontSize:Math.max(1,Math.floor(Math.min(w/10,h/5,96))), fill:light ? '#182230' : '#ffffff', label:'Dimensions'}));
    }
    base = 'placeholder-' + w + 'x' + h;
    saveCanvasFields.filename.value = base + '.png';
    current = saved = undefined;
    undo.length = redo.length = 0;
    zoomFactor = 1;
    zoomInitialized = false;
    byId('canvas').hidden = false;
    install({width:w,height:h}, objects);
    activateCanvas('Untitled canvas');
    current = saved = project();
    status();
    enableOptimization((directory === '/' ? '' : directory + '/') + base + '.png', null, snapshot);
    saveImage.disabled = readOnly;
    byId('saveProject').disabled = readOnly;
}

saveCanvasForm.onsubmit = async event => {
    event.preventDefault();
    if (busy || !width || readOnly) return;
    const folder = saveCanvasFields.folder.value.trim();
    let name = saveCanvasFields.filename.value.trim();
    if (!folder || !name || /[/\\]/.test(name)) {
        saveCanvasError.textContent = 'Enter a workspace folder and a file name without slashes.';
        saveCanvasError.hidden = false;
        return;
    }
    if (!/\.png$/i.test(name)) name += '.png';
    saveCanvasError.hidden = true;
    const submit = event.submitter;
    submit.disabled = true;
    let wrote = false;
    await task(async () => {
        try {
            const blob = await snapshotBlob();
            if (!blob || blob.size > 16777216) throw new Error('PNG could not be saved within the 16 MiB limit.');
            const copy = await saveCopy(folder, name, blob, savedScene());
            saveCanvasFields.filename.value = copy.name;
            id = copy.id;
            directory = id.includes('/') ? id.slice(0,id.lastIndexOf('/')) : '/';
            base = copy.name.replace(/\.png$/i, '');
            mime = 'image/png';
            revision = copy.revision;
            history.replaceState(history.state, '', withSettingsState(routeUrl('image', {image:id})));
            byId('imageName').textContent = id;
            enableOptimization(id, blob.size, snapshot);
            saved = copy.sceneSaved ? current : null;
            status();
            wrote = true;
            if (!copy.sceneSaved) notify('The PNG was saved, but editable layers could not be saved. Retry or download a project copy.', true);
            else notify(copy.staged ? 'Staged ' + id + ' in the Publish queue.' : 'Saved ' + id);
        } catch (error) {
            saveCanvasError.textContent = error.message;
            saveCanvasError.hidden = false;
        } finally {
            submit.disabled = false;
        }
    });
    if (wrote) hidePanel(saveCanvasPanel);
};

saveImage.onclick = () => {
    if (needsPngCopy()) {
        if (saveCanvasPanel.hasAttribute('open')) { hidePanel(saveCanvasPanel); return; }
        if (id) {
            saveCanvasFields.folder.value = directory;
            saveCanvasFields.filename.value = base + '.png';
        }
        saveCanvasError.hidden = true;
        showPanel(saveCanvasPanel, saveImage);
        (saveCanvasFields.folder.value ? saveCanvasFields.filename : saveCanvasFields.folder).focus();
        return;
    }
    task(async () => {
        const output = snapshot();
        let img;
        try { img = output.toDataURL(mime,0.95); }
        finally { output.width = output.height = 0; }
        const body = new FormData();
        body.set('id', id);
        body.set('img', img);
        body.set('revision', revision);
        body.set('imageScene', savedScene(), 'scene.fm.json');
        const result = await request(routeUrl('files', {operation:'save_image'}), body);
        revision = result.revision;
        saved = result.sceneSaved ? current : null;
        status();
        if (!result.sceneSaved) notify('The image was saved, but editable layers could not be saved. Retry or download a project copy.', true);
        else notify(result.staged ? 'Staged image updated in the Publish queue.' : 'Image saved.');
    });
};

function fileAction(field, handle) {
    const input = byId(field);
    input.onchange = async () => {
        const file = input.files[0];
        input.value = '';
        if (!file) return;
        if (file.size > (field === 'projectFile' ? 64 : 16)*1024*1024) return notify('File exceeds import limit.',true);
        try { await handle(file); } catch (error) { fail(error); }
    };
}
fileAction('overlayFile', async file => {
    if (!['image/png','image/jpeg','image/webp'].includes(file.type)) throw new Error('Choose a PNG, JPEG or WebP image.');
    const url = URL.createObjectURL(file);
    try {
        const object = await raster(url);
        object.label = 'Overlay';
        object.scale(Math.min(width/object.width,height/object.height)*0.55);
        object.set({left:width/2,top:height/2});
        add([object]);
    } finally { URL.revokeObjectURL(url); }
});
fileAction('svgFile',async file => {
    const svg = await readSvg(await file.text());
    const scale = Math.min(width/svg.width,height/svg.height)*0.8;
    const matrix = [scale,0,0,scale,(width-svg.width*scale)/2,(height-svg.height*scale)/2];
    for (const layer of svg.objects) util.addTransformToObject(layer,matrix);
    add([groupAsset(svg.objects,'SVG artwork')]);
});
fileAction('libraryIconFile',importIcon);
byId('loadProject').onclick = () => byId('projectFile').click();
fileAction('projectFile',async file => {
    const scene = JSON.parse(await file.text());
    const objects = await restoreProject(scene);
    if (!await decide('Replace the current canvas with this project?', 'Open project',byId('loadProject'))) return;
    install(scene,objects);
    commit();
    // An imported project must not overwrite the image used to launch the editor.
    byId('saveImage').disabled = true;
    byId('imageName').textContent = file.name;
});

function activateCanvas(name) {
    byId('textSize').value = byId('draftTextSize').value = Math.min(180,Math.max(10,Math.round(height/12)));
    commit();
    byId('imageName').textContent = name;
    tools.disabled = inspector.disabled = byId('download').disabled = false;
    for (const tool of ['selectTool', 'crop', 'draw']) byId(tool).disabled = false;
}

if (!id) {
    syncSaveLabel();
    createCanvas(Number(newCanvasFields.width.defaultValue),Number(newCanvasFields.height.defaultValue),null);
} else try {
    const data = await request(routeUrl('files', {operation:'get_image_edit', id}));
    mime = data.info?.mime;
    revision = data.info?.revision;
    if (data.scene) {
        const scene = JSON.parse(data.scene);
        install(scene, await restoreProject(scene));
    } else if (data.type === 'svg' || /\.fm\.json$/i.test(fileName)) {
        const source = new TextDecoder().decode(Uint8Array.from(atob(data.content),c=>c.charCodeAt(0)));
        if (data.type === 'svg') {
            const svg = await readSvg(source);
            install(svg,[groupAsset(svg.objects,'SVG artwork')]);
        } else {
            const scene = JSON.parse(source);
            install(scene,await restoreProject(scene));
        }
    } else {
        if (!mime) throw new Error('Select a valid image.');
        const image = await raster(data.content);
        image.set({left:image.width/2,top:image.height/2,label:'Original'});
        lock(image,true);
        install(image,[image]);
    }
    byId('canvas').hidden = false;
    activateCanvas(id);
    current = saved = project();
    status();
    enableOptimization(id,data.info.sizeByte ?? null,snapshot);
    byId('saveImage').disabled = readOnly || !['image/jpeg','image/png','image/webp'].includes(mime);
    if (data.staged) byId('editStatus').textContent = 'Staged for publication';
    if (byId('saveImage').disabled) notify('Save a project copy or export an image.', 'info');
} catch (error) {
    imageStatus('Image unavailable.');
    fail(error);
}
