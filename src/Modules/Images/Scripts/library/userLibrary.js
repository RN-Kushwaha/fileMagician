/** Store icons and presets in this browser, scoped to the installed app's URL path. */
import { StaticCanvas } from 'fabric';
import { scope, updateItems } from './libraryStore.js';
import { raster, readSvg, restoreProject, serialize } from '../project.js';

export { readIcons, readPresets } from './libraryStore.js';

const maxItems = 32;
const maxStorage = 8 * 1024 * 1024;
const maxSide = 512;
async function pngIcon(file) {
    const signature = new Uint8Array(await file.slice(0,8).arrayBuffer());
    const png = [137,80,78,71,13,10,26,10];
    if (!png.every((byte,index) => byte === signature[index])) throw new Error('Choose a PNG or SVG icon.');

    const source = URL.createObjectURL(file);
    try {
        const icon = await raster(source);
        const scale = Math.min(1,maxSide / Math.max(icon.width,icon.height));
        const preview = document.createElement('canvas');
        preview.width = Math.max(1,Math.round(icon.width * scale));
        preview.height = Math.max(1,Math.round(icon.height * scale));
        preview.getContext('2d').drawImage(icon.getElement(),0,0,preview.width,preview.height);
        return {data:preview.toDataURL('image/png')};
    } finally {
        URL.revokeObjectURL(source);
    }
}

async function svgIcon(file) {
    const {width,height,objects} = await readSvg(await file.text());
    const scene = {format:'fileMagician-1',width,height,layers:objects.map(serialize)};
    return {data:await previewScene(scene),scene};
}

async function previewScene(scene) {
    // Store editable geometry. Render the thumbnail from the same scene using a detached canvas.
    const {width,height} = scene;
    const layers = await restoreProject(scene);
    const scale = Math.min(1,maxSide / Math.max(width,height));
    const canvas = new StaticCanvas(document.createElement('canvas'), {
        width:Math.max(1,Math.round(width * scale)),
        height:Math.max(1,Math.round(height * scale)),
        enableRetinaScaling:false,renderOnAddRemove:false,
    });
    try {
        canvas.add(...layers);
        canvas.setViewportTransform([scale,0,0,scale,0,0]);
        canvas.renderAll();
        return canvas.getElement().toDataURL('image/png');
    } finally {
        await canvas.dispose();
    }
}

function storageUse({data,scene}) {
    return data.length + (scene ? new Blob([JSON.stringify(scene)]).size : 0);
}

export async function saveIcon(file) {
    const svg = /\.svg$/i.test(file.name) || file.type === 'image/svg+xml';
    const icon = await (svg ? svgIcon(file) : pngIcon(file));
    const name = file.name.replace(/\.(png|svg)$/i,'').replace(/[\x00-\x1f\x7f]/g,'').trim().slice(0,100) || 'Custom icon';
    return saveItem(scope,{name,...icon},'icons');
}

export async function savePreset(name, type, scene) {
    return saveItem('presets:' + scope,{name,type,scene,data:await previewScene(scene)},'presets');
}

function saveItem(key, item, kind) {
    const id = crypto.getRandomValues(new Uint32Array(4)).join('-');
    return updateItems(key, items => {
        if (items.length >= maxItems) throw new Error('This library holds up to 32 ' + kind + '. Remove one to add another.');
        if (items.reduce((total, stored) => total + storageUse(stored), storageUse(item)) > maxStorage) {
            throw new Error('This library is full. Remove an item to add another.');
        }
        return [{id,...item}, ...items];
    });
}

export function removeIcon(id) {
    return updateItems(scope,items => items.filter(item => item.id !== id));
}

export function removePreset(id) {
    return updateItems('presets:' + scope,items => items.filter(item => item.id !== id));
}
