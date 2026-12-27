/** An editable, alpha-preserving raster filter running on the editor's 2D backend. */
import { Color, classRegistry, filters } from 'fabric';

export function validColorReplacement(value) {
    if (value == null) return null;
    const hex = /^#[0-9a-f]{6}$/i;
    if (typeof value.source !== 'string' || !hex.test(value.source)
        || typeof value.replacement !== 'string' || !hex.test(value.replacement)
        || !Number.isInteger(value.tolerance) || value.tolerance < 0 || value.tolerance > 100) {
        throw new Error('Invalid image color replacement.');
    }
    return {source:value.source.toLowerCase(),replacement:value.replacement.toLowerCase(),tolerance:value.tolerance};
}

export class ReplaceImageColor extends filters.BaseFilter {
    static type = 'FileMagicianReplaceColor';
    static defaults = {source:'#000000',replacement:'#ffffff',tolerance:0};

    isNeutralState() {
        return this.source === this.replacement;
    }

    applyTo2d({imageData:{data}}) {
        const [r,g,b] = new Color(this.source).getSource();
        const [outR,outG,outB] = new Color(this.replacement).getSource();
        const threshold = 3 * (255 * this.tolerance / 100) ** 2;
        const redShift = outR - r, greenShift = outG - g, blueShift = outB - b;
        for (let offset = 0; offset < data.length; offset += 4) {
            if (!data[offset + 3]) continue;
            const distance = (data[offset] - r) ** 2 + (data[offset + 1] - g) ** 2 + (data[offset + 2] - b) ** 2;
            if (distance > threshold) continue;
            data[offset] += redShift;
            data[offset + 1] += greenShift;
            data[offset + 2] += blueShift;
        }
    }
}

classRegistry.setClass(ReplaceImageColor);
