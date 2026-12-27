/** Raster grading values are stored separately from the existing filter stack. */
import { FabricImage, filters } from 'fabric';

const identity = [1,0,0,0,0, 0,1,0,0,0, 0,0,1,0,0, 0,0,0,1,0];
const gray = [.2126,.7152,.0722,0,0, .2126,.7152,.0722,0,0, .2126,.7152,.0722,0,0, 0,0,0,1,0];
const sepia = [.393,.769,.189,0,0, .349,.686,.168,0,0, .272,.534,.131,0,0, 0,0,0,1,0];
const mix = (matrix, amount) => new filters.ColorMatrix({
    matrix:matrix.map((value,index) => identity[index] + (value - identity[index]) * amount),
});
const tone = {
    brightness:[-100,100, value => new filters.Brightness({brightness:value / 100})],
    contrast:[-100,100, value => new filters.Contrast({contrast:value / 100})],
    saturation:[-100,100, value => new filters.Saturation({saturation:value / 100})],
    warmth:[-100,100, value => mix([1.2,0,0,0,.06, 0,1,0,0,0, 0,0,.8,0,-.06, 0,0,0,1,0],value / 100)],
    blur:[0,100, value => new filters.Blur({blur:value / 100})],
    grayscale:[0,100, value => mix(gray,value / 100)],
    sepia:[0,100, value => mix(sepia,value / 100)],
    hue:[-180,180, value => new filters.HueRotation({rotation:value / 180})],
};

export function validGrade(grade) {
    if (grade === undefined) return {};
    if (!grade || typeof grade !== 'object' || Array.isArray(grade)) throw new Error('Invalid image adjustments.');
    const values = {};
    for (const [key,value] of Object.entries(grade)) {
        const range = Object.hasOwn(tone,key) && tone[key];
        if (!range || !Number.isInteger(value) || value < range[0] || value > range[1]) {
            throw new Error('Invalid image adjustment.');
        }
        if (value) values[key] = value;
    }
    return values;
}

export function gradeFilters(grade) {
    return Object.entries(tone).flatMap(([key,[,,filter]]) => grade[key] ? [filter(grade[key])] : []);
}

export function rasterTarget(canvas) {
    const selected = canvas.getActiveObject();
    if (selected) return selected instanceof FabricImage ? selected : null;
    return canvas.getObjects().find(object => object instanceof FabricImage);
}
