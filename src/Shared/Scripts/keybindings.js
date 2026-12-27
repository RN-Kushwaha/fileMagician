import { preference, setPreference } from './preferences.js';

const primary = /Mac|iPhone|iPad/.test(navigator.platform || '') ? 'Meta' : 'Ctrl';
export const shortcutActions = [
    {id:'search', label:'Search Explorer', scope:'workspace', default:'Ctrl+Shift+KeyF'},
    {id:'history', label:'Open file history', scope:'workspace', default:'Ctrl+Shift+KeyH'},
    {id:'explorer', label:'Toggle Explorer', scope:'workspace', default:'Ctrl+KeyB'},
    {id:'terminal', label:'Toggle terminal', scope:'workspace', default:'Ctrl+Backquote'},
    {id:'save', label:'Save current file', scope:'editor', default:primary+'+KeyS'},
    {id:'find', label:'Find in editor', scope:'editor', default:primary+'+KeyF'},
    {id:'editorReplace', label:'Find and replace', scope:'editor', default:primary+'+Alt+KeyF'},
    {id:'editorFindNext', label:'Find next', scope:'editor', default:'F3'},
    {id:'editorFindPrevious', label:'Find previous', scope:'editor', default:'Shift+F3'},
    {id:'editorGoToLine', label:'Go to line', scope:'editor', default:'Alt+Shift+KeyL'},
    {id:'editorComment', label:'Toggle line comment', scope:'editor', default:primary+'+Slash'},
    {id:'editorUndo', label:'Undo in code editor', scope:'editor', default:primary+'+KeyZ'},
    {id:'editorRedo', label:'Redo in code editor', scope:'editor', default:primary+'+Shift+KeyZ'},
    {id:'editorSaveAll', label:'Save all open files', scope:'editor', default:''},
    {id:'editorNew', label:'New editor file', scope:'editor', default:''},
    {id:'editorClose', label:'Close current tab', scope:'editor', default:''},
    {id:'editorNext', label:'Next editor tab', scope:'editor', default:''},
    {id:'editorPrevious', label:'Previous editor tab', scope:'editor', default:''},
    {id:'editorPreview', label:'Toggle document preview', scope:'editor', default:''},
    {id:'settings', label:'Open settings from editor', scope:'editor', default:primary+'+Comma'},
    {id:'imageUndo', label:'Undo in image editor', scope:'image', default:primary+'+KeyZ'},
    {id:'imageRedo', label:'Redo in image editor', scope:'image', default:primary+'+Shift+KeyZ'},
    {id:'imageDelete', label:'Remove selected image layer', scope:'image', default:'Delete'},
    {id:'imageSave', label:'Save image', scope:'image', default:primary+'+KeyS'},
    {id:'imageDownload', label:'Download PNG', scope:'image', default:''},
    {id:'imageSelect', label:'Select tool', scope:'image', default:'KeyV'},
    {id:'imageCrop', label:'Crop tool', scope:'image', default:'KeyC'},
    {id:'imageDraw', label:'Draw tool', scope:'image', default:'KeyB'},
    {id:'imageRectangle', label:'Draw rectangle', scope:'image', default:''},
    {id:'imageEllipse', label:'Draw ellipse', scope:'image', default:''},
    {id:'imageTriangle', label:'Draw triangle', scope:'image', default:''},
    {id:'imageLine', label:'Draw line', scope:'image', default:''},
    {id:'imageArrow', label:'Draw arrow', scope:'image', default:''},
    {id:'imageText', label:'Add image text', scope:'image', default:''},
    {id:'imageWatermark', label:'Add watermark', scope:'image', default:''},
    {id:'imageRotate', label:'Rotate image', scope:'image', default:'KeyR'},
    {id:'imageFlipHorizontal', label:'Flip image horizontally', scope:'image', default:''},
    {id:'imageFlipVertical', label:'Flip image vertically', scope:'image', default:''},
    {id:'imageZoomIn', label:'Zoom in on image', scope:'image', default:'Equal'},
    {id:'imageZoomOut', label:'Zoom out on image', scope:'image', default:'Minus'},
    {id:'imageZoomFit', label:'Fit image to canvas', scope:'image', default:'Digit0'},
    {id:'imageDuplicate', label:'Duplicate image layer', scope:'image', default:''},
    {id:'imageCopy', label:'Copy image layers', scope:'image', default:primary+'+KeyC'},
    {id:'imagePaste', label:'Paste image layers', scope:'image', default:primary+'+KeyV'},
    {id:'imageGroup', label:'Group image layers', scope:'image', default:primary+'+Alt+KeyG'},
    {id:'imageUngroup', label:'Ungroup image layers', scope:'image', default:primary+'+Alt+Shift+KeyG'},
    {id:'imageRaise', label:'Raise image layer', scope:'image', default:''},
    {id:'imageLower', label:'Lower image layer', scope:'image', default:''},
    {id:'imageTools', label:'Toggle image tools', scope:'image', default:''},
    {id:'imageOptimize', label:'Optimize image', scope:'image', default:''},
    {id:'imageSaveProject', label:'Save image project copy', scope:'image', default:''},
];
const actions = new Map(shortcutActions.map(action => [action.id, action]));
const keyPattern = /^(?:Ctrl\+)?(?:Meta\+)?(?:Alt\+)?(?:Shift\+)?(?:Key[A-Z]|Digit[0-9]|Numpad[0-9]|NumpadAdd|NumpadSubtract|F(?:[1-9]|1[0-9]|2[0-4])|Backquote|Comma|Period|Slash|Semicolon|Quote|BracketLeft|BracketRight|Backslash|Minus|Equal|Delete|Backspace|PageUp|PageDown|Home|End|Arrow(?:Up|Down|Left|Right))$/;

export function shortcutFromEvent(event) {
    if (event.isComposing || event.repeat || event.getModifierState('AltGraph') || !keyPattern.test(event.code)) return null;
    return [event.ctrlKey && 'Ctrl', event.metaKey && 'Meta', event.altKey && 'Alt', event.shiftKey && 'Shift', event.code].filter(Boolean).join('+');
}
function savedBindings() {
    try { const value = JSON.parse(preference('keybindings', '{}')); return value && typeof value === 'object' && !Array.isArray(value) ? value : {}; }
    catch { return {}; }
}
function bindingFrom(id, saved) {
    const action = actions.get(id);
    if (!action) return '';
    if (Object.hasOwn(saved, id) && (saved[id] === '' || typeof saved[id] === 'string' && keyPattern.test(saved[id]))) return saved[id];
    // Preserve the previous opt-out settings for existing installations.
    if ((id === 'search' || id === 'history') && preference('shortcuts.' + id, 'true') === 'false') return '';
    return action.default;
}
export function binding(id) { return bindingFrom(id, savedBindings()); }
function activeKeys(id, saved) {
    const value = bindingFrom(id, saved);
    if (!value) return [];
    const defaults = actions.get(id)?.default;
    if (value !== defaults) return [value];
    if (id === 'editorRedo') return [value, primary + '+KeyY'];
    if (id === 'imageDelete') return [value, 'Backspace'];
    if (id === 'imageZoomIn') return [value, 'Shift+Equal', 'NumpadAdd'];
    if (id === 'imageZoomOut') return [value, 'NumpadSubtract'];
    return [value];
}
export function bindingLabels(id) { return activeKeys(id, savedBindings()).map(shortcutLabel).join(' / ') || 'Disabled'; }
export function shortcutAction(event, ids) {
    const value = shortcutFromEvent(event);
    if (!value) return null;
    const saved = savedBindings();
    return ids.find(id => activeKeys(id, saved).includes(value)) ?? null;
}
export function matchesShortcut(event, id) {
    return shortcutAction(event, [id]) === id;
}
export function setBinding(id, value) {
    if (!actions.has(id) || (value !== '' && !keyPattern.test(value))) return false;
    const saved = savedBindings(); saved[id] = value;
    return setPreference('keybindings', JSON.stringify(saved));
}
export function resetBinding(id) {
    if (!actions.has(id)) return false;
    // Write the default explicitly so old opt-out flags do not override a reset.
    return setBinding(id, actions.get(id).default);
}
export function resetAllBindings() {
    const saved = savedBindings();
    for (const action of shortcutActions) saved[action.id] = action.default;
    return setPreference('keybindings', JSON.stringify(saved));
}
export function bindingConflict(id, value) {
    if (!value) return null;
    const action = actions.get(id);
    const saved = savedBindings();
    const candidateKeys = value === action.default ? activeKeys(id, {...saved, [id]:value}) : [value];
    return shortcutActions.find(other => other.id !== id && activeKeys(other.id, saved).some(key => candidateKeys.includes(key)) &&
        (other.scope === action.scope || (other.scope !== 'image' && action.scope !== 'image'))) ?? null;
}
/** These combinations commonly belong to the browser, OS, or editing controls.
 * Availability varies, so warn rather than claiming to detect interception. */
export function shortcutWarning(value) {
    if (!value) return '';
    const parts = value.split('+'), key = parts.at(-1);
    const primaryKey = parts.includes('Ctrl') || parts.includes('Meta');
    const alt = parts.includes('Alt'), shift = parts.includes('Shift');
    if (['F1','F5','F11','F12'].includes(key)) return 'This function key may be reserved by your browser or operating system.';
    if (primaryKey && ((!alt && ['KeyL','KeyT','KeyW','KeyN','KeyR','KeyP','KeyD','KeyQ'].includes(key)) ||
        (shift && ['KeyI','KeyJ','KeyT','KeyN'].includes(key)) || (alt && ['KeyI','KeyJ'].includes(key)))) {
        return 'This combination may be reserved by your browser or operating system and may not reach fileMagician.';
    }
    if (primaryKey && !alt && !shift && ['KeyA','KeyC','KeyV','KeyX'].includes(key)) {
        return 'This combination normally controls text selection or the clipboard in editors.';
    }
    return '';
}
export function shortcutLabel(value) {
    if (!value) return 'Disabled';
    const names = {Meta:'Cmd', Ctrl:'Ctrl', Alt:'Alt', Shift:'Shift', Backquote:'`', Comma:',', Period:'.', Slash:'/', Semicolon:';', Quote:"'", BracketLeft:'[', BracketRight:']', Backslash:'\\', Minus:'−', Equal:'=', NumpadAdd:'Numpad +', NumpadSubtract:'Numpad −'};
    return value.split('+').map(part => names[part] || part.replace(/^(Key|Digit)/, '')).join('+');
}
