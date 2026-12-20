/** Open strokes stay open when a filled finish is selected. */
import { Color } from 'fabric';

export function canFillShape(object) {
    if (object.isType('Rect','Circle','Ellipse','Polygon','Triangle')) return true;
    return object.isType('Path') && object.path.at(-1)?.[0] === 'Z'
        && object.path.filter(([command]) => command === 'Z').length === object.path.filter(([command]) => command === 'M').length;
}

export function shapePaint(color, width, finish, fillable) {
    const {fill,stroke} = shapeFinish(finish,fillable);
    return {fill:fill ? new Color(color).setAlpha(fill).toRgba() : null,stroke:color,strokeWidth:width * stroke};
}

function shapeFinish(finish, fillable) {
    return {
        fill:fillable && finish === 'solid' ? 1 : fillable && finish === 'tinted' ? .22 : 0,
        stroke:finish === 'bold' ? 1.65 : 1,
    };
}

export function closedShapeElement(tag, path = '') {
    if (['circle','ellipse','rect','polygon'].includes(tag)) return true;
    if (tag !== 'path') return false;
    const segments = path.match(/[mM][^mM]*/g) ?? [];
    return segments.length > 0 && segments.every(segment => /z\s*$/i.test(segment));
}

export function styleShapePreview(svg, finish) {
    svg.style.strokeWidth = shapeFinish(finish,false).stroke * 1.8;
    for (const element of svg.children) {
        const fillable = closedShapeElement(element.localName,element.getAttribute('d') ?? '');
        const {fill} = shapeFinish(finish,fillable);
        if (fill) {
            element.style.fill = 'currentColor';
            element.style.fillOpacity = fill;
        }
    }
}
