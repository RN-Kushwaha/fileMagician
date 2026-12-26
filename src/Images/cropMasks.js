const oval = 'M 0.5 0 A 0.5 0.5 0 1 1 0.5 1 A 0.5 0.5 0 1 1 0.5 0 Z';
const outlines = {
    rectangle:'M 0 0 H 1 V 1 H 0 Z',
    square:'M 0 0 H 1 V 1 H 0 Z',
    'rounded-rectangle':'M .2 0 H .8 Q 1 0 1 .2 V .8 Q 1 1 .8 1 H .2 Q 0 1 0 .8 V .2 Q 0 0 .2 0 Z',
    circle:oval,
    ellipse:oval,
    heart:'M 0.5 1 C 0.44 0.94 0 0.61 0 0.31 C 0 0.02 0.31 -0.11 0.5 0.14 C 0.69 -0.11 1 0.02 1 0.31 C 1 0.61 0.56 0.94 0.5 1 Z',
    diamond:'M .5 0 L 1 .5 .5 1 0 .5 Z',
    triangle:'M .5 0 L 1 1 H 0 Z',
    hexagon:'M .25 0 H .75 L 1 .5 .75 1 H .25 L 0 .5 Z',
    star:'M .5 0 L .62 .36 1 .38 .71 .62 .81 1 .5 .78 .19 1 .29 .62 0 .38 .38 .36 Z',
};
export const paths = Object.fromEntries(Object.entries(outlines).map(([shape, path]) => [shape, new Path2D(path)]));
export const MAX_CROP_MASKS = 16;
export const isShapedCrop = shape => typeof shape === 'string' && Object.hasOwn(outlines, shape) && shape !== 'rectangle' && shape !== 'square';
export const isFixedCrop = shape => !['rectangle', 'rounded-rectangle', 'ellipse'].includes(shape);

export function readCropMasks(masks = []) {
    if (!Array.isArray(masks) || masks.length > MAX_CROP_MASKS || masks.some(mask =>
        !mask || !isShapedCrop(mask.shape) || !Array.isArray(mask.matrix) || mask.matrix.length !== 6
        || !mask.matrix.every(value => Number.isFinite(value) && Math.abs(value) <= 1000000))) {
        throw new Error('Invalid crop mask in image project.');
    }
    return masks;
}

export function clipSvg(svg, masks) {
    if (!masks.length) return svg;
    const definitions = masks.map(({shape, matrix}, index) =>
        `<clipPath id="crop-${index}"><path d="${outlines[shape]}" transform="matrix(${matrix.join(' ')})"/></clipPath>`).join('');
    const groups = masks.map((_, index) => `<g clip-path="url(#crop-${index})">`).join('');
    return svg.replace('</defs>', definitions + '</defs>' + groups)
        .replace(/<\/svg>$/, '</g>'.repeat(masks.length) + '</svg>');
}
