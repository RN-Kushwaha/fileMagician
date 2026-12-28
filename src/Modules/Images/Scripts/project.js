/**
 * Store image data and independent layers in a portable project. Reconstruct
 * allowlisted shapes and properties instead of loading arbitrary Fabric JSON.
 */
import { FabricImage, Group, LayoutManager, IText, Rect, Path, Triangle, Ellipse, Polygon, Polyline,
    Circle, Line, filters, Canvas2dFilterBackend, setFilterBackend, loadSVGFromString } from 'fabric';
import { gradeFilters, validGrade } from './tools/grade.js';
import { ReplaceImageColor, validColorReplacement } from './tools/replaceColor.js';
import { Connector, connectorPointLimit, readConnector, validLayerId } from './canvas/connectors.js';

// CPU filters also work on hosts without WebGL and for large photos.
setFilterBackend(new Canvas2dFilterBackend());
export const effects = {
    Grayscale: () => new filters.Grayscale(),
    Sepia: () => new filters.Sepia(),
    Invert: () => new filters.Invert(),
    Blur: () => new filters.Blur({blur:0.18}),
    Brighten: () => new filters.Brightness({brightness:0.18}),
    Emboss: () => new filters.Convolute({matrix:[-2,-1,0,-1,1,1,0,1,2]}),
    Pixelate: () => new filters.Pixelate({blocksize:6})
};

export function applyEffects(image, names, grade = image.grade, replacement = image.colorReplacement) {
    image.effects = [...names];
    image.grade = validGrade(grade);
    image.colorReplacement = validColorReplacement(replacement);
    image.filters = [...names.map(name => effects[name]()), ...gradeFilters(image.grade)];
    if (image.colorReplacement) image.filters.push(new ReplaceImageColor(image.colorReplacement));
    image.applyFilters();
    image.set('dirty', true);
}

function check(condition, message = 'Invalid or unsupported project data.') {
    if (!condition) throw new Error(message);
}

export function dimensions(w, h) {
    check([w,h].every(n => Number.isInteger(n) && n > 0 && n <= 8192) && w*h <= 12000000,
        'Images must fit within 12 megapixels and 8,192 pixels per side.');
}

export async function raster(source) {
    const image = new Image();
    image.src = source;
    await image.decode();
    const {naturalWidth:w, naturalHeight:h} = image;
    dimensions(w,h);
    // Embed a still frame, including for animated inputs. No server URLs or
    // session-bound data should be needed to open a downloaded project.
    const canvas = document.createElement('canvas');
    canvas.width = w;
    canvas.height = h;
    try {
        canvas.getContext('2d').drawImage(image, 0, 0);
        return imageFromPng(canvas.toDataURL());
    } finally {
        canvas.width = canvas.height = 0;
        image.removeAttribute('src');
    }
}

async function imageFromPng(src) {
    const image = new Image();
    image.src = src;
    await image.decode();
    dimensions(image.naturalWidth, image.naturalHeight);
    return new FabricImage(image);
}

const numeric = ['left','top','angle','scaleX','scaleY','skewX','skewY','width','height',
    'opacity','strokeWidth','rx','ry','radius','fontSize','x1','x2','y1','y2'];
const flags = ['flipX','flipY','visible','underline','locked','canvasBackground'];
const text = ['fontFamily','fontWeight','fontStyle','text','strokeLineCap','strokeLineJoin'];
const fields = [...numeric, ...flags, ...text, 'label','originX','originY','fill','fillRule','stroke','strokeDashArray','points','path','effects','src'];

export function groupAsset(parts, label) {
    return parts.length === 1 ? parts[0] : new Group(parts, {label});
}

export const PROJECT_LAYER_LIMIT = 500;
export const PROJECT_GROUP_DEPTH = 8;

export function sceneUsage(objects) {
    let layers = 0, pixels = 0, depth = 0;
    for (const object of objects) {
        layers++;
        if (object instanceof FabricImage) pixels += object.width * object.height;
        if (object instanceof Group) {
            const children = sceneUsage(object.getObjects());
            layers += children.layers;
            pixels += children.pixels;
            depth = Math.max(depth, children.depth + 1);
        }
    }
    return {layers,pixels,depth};
}

/** Retain saved group-local coordinates during initialization. */
class SavedGroupLayout extends LayoutManager {
    getLayoutResult(context) {
        if (context.type !== 'initialization') return super.getLayoutResult(context);
    }
}

export function serialize(object) {
    const data = object.toObject(['label','locked','effects','canvasBackground']);
    const layer = {type:data.type};
    for (const key of fields) if (data[key] != null) layer[key] = data[key];
    if (object.layerId) layer.layerId = object.layerId;
    if (object instanceof Connector) layer.connector = {
        heads:[...object.heads], links:object.links.map(link => link && {...link}), curved:object.curved,
        curves:object.curves.map(pair => pair && pair.map(({x,y}) => ({x,y}))),
    };
    if (object instanceof FabricImage) {
        layer.effects = [...(object.effects || [])];
        if (Object.keys(object.grade ?? {}).length) layer.grade = {...object.grade};
        if (object.colorReplacement) layer.colorReplacement = {...object.colorReplacement};
    }
    if (object instanceof Group) layer.objects = object.getObjects().map(serialize);
    return layer;
}

function number(value) {
    check(Number.isFinite(value) && Math.abs(value) <= 1000000);
    return value;
}

function color(value) {
    check(typeof value === 'string' && /^[#\w.,%() \-]{1,100}$/.test(value)
        && CSS.supports('color',value) && !/var\(/i.test(value), 'Unsupported layer color: ' + value);
    return value;
}

function shape(item, type, options) {
    if (type === 'Rect') return new Rect(options);
    if (type === 'Ellipse') return new Ellipse(options);
    if (type === 'Circle') return new Circle(options);
    if (type === 'Triangle') return new Triangle(options);
    if (type === 'IText') {
        check(typeof item.text === 'string' && item.text.length <= 65536);
        check(options.fontSize > 0 && options.fontSize <= 1024);
        return new IText(item.text, options);
    }
    if (type === 'Path') {
        check(Array.isArray(item.path) && item.path.length <= 50000);
        for (const segment of item.path) {
            check(Array.isArray(segment) && typeof segment[0] === 'string'
                && ({M:3,L:3,C:7,Q:5,Z:1})[segment[0]] === segment.length, 'Unsupported path segment: ' + segment[0]);
            segment.slice(1).forEach(number);
        }
        return new Path(item.path, options);
    }
    if (type === 'Polygon' || type === 'Polyline') {
        check(Array.isArray(item.points) && item.points.length <= 50000);
        const points = item.points.map(p => ({x:number(p.x), y:number(p.y)}));
        if (type === 'Polyline' && item.connector !== undefined) {
            check(points.length >= 2 && points.length <= connectorPointLimit);
            return new Connector(points, options, readConnector(item.connector, points.length));
        }
        return type === 'Polygon' ? new Polygon(points, options) : new Polyline(points, options);
    }
    if (type === 'Line') {
        const {x1,y1,x2,y2} = options;
        return new Line([x1,y1,x2,y2].map(number), options);
    }
    throw new Error('Unsupported layer type.');
}

export function lock(object, locked) {
    object.set({locked, selectable:!locked, evented:!locked});
}

export async function restoreProject(project) {
    check(project?.format === 'fileMagician-1' && Array.isArray(project.layers) && project.layers.length <= PROJECT_LAYER_LIMIT);
    dimensions(project.width, project.height);
    let pixels = 0, layers = 0;
    async function restoreLayer(layer, depth) {
        check(layer && typeof layer === 'object' && ++layers <= PROJECT_LAYER_LIMIT && depth <= PROJECT_GROUP_DEPTH);
        const opts = {fill:null, stroke:null};
        for (const key of numeric) if (layer[key] != null) opts[key] = number(layer[key]);
        for (const key of flags) if (layer[key] != null) opts[key] = !!layer[key];
        for (const key of text) {
            if (key === 'text' || layer[key] == null) continue;
            if (key === 'fontWeight' && Number.isFinite(layer[key])) {
                check(layer[key] >= 1 && layer[key] <= 1000);
                opts[key] = layer[key];
                continue;
            }
            check(typeof layer[key] === 'string' && /^[\w .-]{0,80}$/.test(layer[key]));
            opts[key] = layer[key];
        }
        for (const key of ['fill','stroke']) {
            const paint = layer[key];
            if (paint != null && paint !== '' && paint !== 'none') opts[key] = color(paint);
        }
        if (layer.label != null) {
            check(typeof layer.label === 'string' && layer.label.length <= 100);
            opts.label = layer.label;
        }
        for (const [key, values] of [['originX',['left','center','right']], ['originY',['top','center','bottom']],
            ['fillRule',['nonzero','evenodd']]]) {
            if (layer[key] == null) continue;
            check(values.includes(layer[key]));
            opts[key] = layer[key];
        }
        if (layer.strokeDashArray) {
            check(Array.isArray(layer.strokeDashArray) && layer.strokeDashArray.length <= 32);
            opts.strokeDashArray = layer.strokeDashArray.map(number);
        }
        let object;
        if (layer.type === 'Image') {
            const {src, effects:names} = layer;
            check(typeof src === 'string' && src.startsWith('data:image/png;base64,iVBORw0KGgo'));
            const head = Uint8Array.from(atob(src.slice(22,54)), c => c.charCodeAt(0));
            const view = new DataView(head.buffer);
            const w = view.getUint32(16), h = view.getUint32(20);
            dimensions(w,h);
            pixels += w*h;
            check(pixels <= 32000000, 'Project images exceed 32 megapixels combined.');
            check(Array.isArray(names) && names.length <= 12 && names.every(name => typeof name === 'string' && Object.hasOwn(effects,name)));
            object = await imageFromPng(src);
            check(object.width === w && object.height === h);
            object.set({...opts, width:w, height:h});
            if (names.length || layer.grade !== undefined || layer.colorReplacement !== undefined) {
                applyEffects(object,names,layer.grade,layer.colorReplacement);
            }
        } else if (layer.type === 'Group') {
            check(Array.isArray(layer.objects) && layer.objects.length >= 1 && layer.objects.length <= PROJECT_LAYER_LIMIT);
            const parts = [];
            for (const part of layer.objects) parts.push(await restoreLayer(part, depth + 1));
            object = new Group(parts, {...opts, layoutManager:new SavedGroupLayout()});
        } else {
            object = shape(layer, layer.type, opts);
        }
        if (layer.layerId !== undefined) {
            check(validLayerId(layer.layerId));
            object.layerId = layer.layerId;
        }
        lock(object, !!layer.locked);
        return object;
    }
    const objects = [];
    for (const layer of project.layers) objects.push(await restoreLayer(layer, 0));
    return objects;
}

// Parse only static vector geometry. Never attach imported XML to the page
// or allow links, stylesheets, scripts, embedded images or external resources.
export async function readSvg(source) {
    const error = 'Use a simple SVG with paths, shapes and plain text only.';
    check(source.length <= 1000000 && !/<!DOCTYPE|<!ENTITY|<\?xml-stylesheet/i.test(source),error);
    const xml = new DOMParser().parseFromString(source,'image/svg+xml');
    const root = xml.documentElement;
    check(root.localName === 'svg' && xml.getElementsByTagName('*').length <= 500, error);
    const tags = new Set(['svg','g','path','line','rect','polygon','polyline','circle','ellipse','text','title','desc']);
    const attrs = new Set(('xmlns width height viewBox preserveAspectRatio d points x y x1 y1 x2 y2 r rx ry cx cy transform ' +
        'fill stroke stroke-width stroke-linecap stroke-linejoin opacity fill-opacity stroke-opacity fill-rule ' +
        'font-size font-family font-weight font-style text-anchor').split(' '));
    for (const node of xml.getElementsByTagName('*')) {
        check(tags.has(node.tagName), error);
        for (const attr of Array.from(node.attributes)) {
            if (['id','class','version','xmlns:xlink'].includes(attr.name)) node.removeAttribute(attr.name);
            else {
                check(attrs.has(attr.name) && !/url\s*\(|[<>"'\\;{}]/i.test(attr.value), error);
                if (['fill','stroke'].includes(attr.name) && attr.value !== 'none') color(attr.value);
            }
        }
    }
    const {objects,options} = await loadSVGFromString(new XMLSerializer().serializeToString(root));
    const layers = objects.filter(Boolean).map(object => {
        if (object.type === 'text') {
            const {type, ...options} = object.toObject();
            object = new IText(object.text,{...options,styles:{},fontFamily:'Arial'});
        }
        object.setPositionByOrigin(object.getCenterPoint(),'center','center');
        const point = object.getCenterPoint();
        object.set({originX:'center',originY:'center',left:point.x,top:point.y,label:'SVG ' + object.type});
        return object;
    });
    check(layers.length, error);
    const width = Math.round(options.width || 512), height = Math.round(options.height || 512);
    dimensions(width,height);
    return {width,height,objects:layers};
}
