/** Sample the selected raster layer in scene coordinates and edit its replacement. */
import { Color, getFilterBackend, util } from 'fabric';
import { byId, fail, notify } from '../../../../Shared/Scripts/api.js';
import { rasterTarget } from './grade.js';
import { applyEffects } from '../project.js';
import { ReplaceImageColor } from './replaceColor.js';

const initial = {source:'#000000',replacement:'#ffffff',tolerance:20};

async function sample(image, point) {
    const x = Math.floor(point.x + image.width / 2 + image.cropX);
    const y = Math.floor(point.y + image.height / 2 + image.cropY);
    if (x < image.cropX || y < image.cropY || x >= image.cropX + image.width || y >= image.cropY + image.height) return null;
    let pixels = image.getElement();
    // Sample immediately before the replacement stage, even when editing an existing replacement.
    if (image.colorReplacement && image.filters.some(filter => filter instanceof ReplaceImageColor && !filter.isNeutralState())) {
        const original = new Image();
        original.src = image.getSrc();
        await original.decode();
        const stack = image.filters.filter(filter => !(filter instanceof ReplaceImageColor) && !filter.isNeutralState());
        pixels = original;
        if (stack.length) {
            pixels = document.createElement('canvas');
            pixels.width = original.naturalWidth;
            pixels.height = original.naturalHeight;
            getFilterBackend().applyFilters(stack,original,pixels.width,pixels.height,pixels);
        }
    }
    const swatch = document.createElement('canvas');
    swatch.width = swatch.height = 1;
    const context = swatch.getContext('2d');
    context.drawImage(pixels,x,y,1,1,0,0,1,1);
    const [r,g,b,a] = context.getImageData(0,0,1,1).data;
    return a ? '#' + new Color([r,g,b,1]).toHex().toLowerCase() : null;
}

export function setupReplaceColorPanel(canvas, {commit, onPick}) {
    const area = byId('canvasArea');
    const panel = byId('replaceColorControls');
    const source = byId('replaceColorSource');
    const replacement = byId('replaceColorTarget');
    const tolerance = byId('replaceColorTolerance');
    const output = byId('replaceColorToleranceValue');
    const picker = byId('pickReplaceColor');
    const reset = byId('resetReplaceColor');
    let image, previous, pending;

    function stopPicking() {
        if (!pending) return false;
        pending = undefined;
        picker.setAttribute('aria-pressed','false');
        area.removeAttribute('data-picking-color');
        onPick(false);
        return true;
    }
    function sync() {
        const target = rasterTarget(canvas);
        panel.hidden = !target;
        const value = target?.colorReplacement ?? null;
        const signature = JSON.stringify(value);
        if (image !== target || previous !== signature) {
            stopPicking();
            image = target;
            previous = signature;
            const draft = value ?? initial;
            source.value = draft.source;
            replacement.value = draft.replacement;
            tolerance.value = draft.tolerance;
            output.value = tolerance.value + '%';
        }
        reset.disabled = !value;
    }
    tolerance.oninput = () => { output.value = tolerance.value + '%'; };
    picker.onclick = () => {
        if (stopPicking() || !image) return;
        pending = {image};
        picker.setAttribute('aria-pressed','true');
        area.setAttribute('data-picking-color','');
        onPick(true);
        notify('Click the image layer to sample a color. Escape cancels.');
    };
    canvas.upperCanvasEl.addEventListener('pointerdown', async event => {
        if (!pending || event.button !== 0) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        const request = pending;
        const point = util.transformPoint(canvas.getScenePoint(event),util.invertTransform(request.image.calcTransformMatrix()));
        try {
            const color = await sample(request.image,point);
            if (pending !== request) return;
            if (!color) return notify('Pick a visible pixel on the image layer.',true);
            source.value = color;
            stopPicking();
            notify('Sampled ' + color + '.');
        } catch (error) {
            if (pending !== request) return;
            stopPicking();
            fail(error);
        }
    },true);
    document.addEventListener('keydown',event => {
        if (event.key === 'Escape' && stopPicking()) {
            event.preventDefault();
            event.stopImmediatePropagation();
            picker.focus({preventScroll:true});
        }
    },true);

    byId('applyReplaceColor').onclick = () => {
        if (!image) return;
        stopPicking();
        applyEffects(image,image.effects ?? [],image.grade,
            {source:source.value,replacement:replacement.value,tolerance:tolerance.valueAsNumber});
        commit();
    };
    reset.onclick = () => {
        if (!image?.colorReplacement) return;
        stopPicking();
        applyEffects(image,image.effects ?? [],image.grade,null);
        commit();
    };
    return {sync,stopPicking};
}
