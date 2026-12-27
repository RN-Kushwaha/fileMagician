/** Turn a selection into a portable scene without changing its live canvas objects. */
import { IText, util } from 'fabric';
import { groupAsset, restoreProject, serialize } from '../project.js';

const format = 'fileMagician-1';

export function capturePreset(objects, {width,height}, type) {
    const style = type === 'text';
    if (!objects.length || (style && !(objects.length === 1 && objects[0] instanceof IText))) {
        throw new Error(style ? 'Select a single text layer.' : 'Select at least one layer.');
    }
    const source = {format,width,height,layers:objects.map(serialize)};
    const matrices = objects.map(object => object.calcTransformMatrix().slice());
    return async () => {
        const layers = await restoreProject(source);
        if (style) {
            // A style reuses typography and paint with editable placeholder text.
            const [text] = layers;
            text.set({text:'Your text here',left:0,top:0,angle:0,scaleX:1,scaleY:1,
                skewX:0,skewY:0,flipX:false,flipY:false,label:'Text'});
        } else {
            // Members of a Fabric multi-selection use coordinates relative to that selection.
            layers.forEach((object,index) => util.applyTransformToObject(object,matrices[index]));
        }
        const art = groupAsset(layers,'Component');
        art.setCoords();
        const bounds = art.getBoundingRect();
        if (!Number.isFinite(bounds.width + bounds.height) || bounds.width <= 0 || bounds.height <= 0) {
            throw new Error('The selection does not have usable dimensions.');
        }
        const scale = Math.min(1,2048 / Math.max(bounds.width,bounds.height));
        util.addTransformToObject(art,[scale,0,0,scale,-bounds.left*scale,-bounds.top*scale]);
        art.setCoords();
        return {format,width:Math.ceil(bounds.width*scale),height:Math.ceil(bounds.height*scale),layers:[serialize(art)]};
    };
}
