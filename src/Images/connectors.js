import { Color, Control, Point, Polyline, controlsUtils, util } from 'fabric';

const anchors = {left:[-.5,0], right:[.5,0], top:[0,-.5], bottom:[0,.5]};
export const connectorHeads = ['none','arrow','circle','square'];
export const connectorPointLimit = 256;
export const validLayerId = id => typeof id === 'string' && /^[a-f0-9]{24}$/.test(id);
const newLayerId = () => Array.from(crypto.getRandomValues(new Uint8Array(12)), byte => byte.toString(16).padStart(2,'0')).join('');

function allLayers(objects, layers = []) {
    for (const object of objects) {
        layers.push(object);
        if (object.getObjects) allLayers(object.getObjects(),layers);
    }
    return layers;
}

/** Copies keep connections within the copied selection and release external endpoints. */
export function renewConnectorIds(objects) {
    const layers = allLayers(objects);
    const ids = new Map();
    for (const layer of layers) {
        if (!layer.layerId) continue;
        const id = newLayerId();
        ids.set(layer.layerId, id);
        layer.layerId = id;
    }
    for (const layer of layers) {
        if (!(layer instanceof Connector)) continue;
        layer.links = layer.links.map(link => link && ids.has(link.id) ? {...link,id:ids.get(link.id)} : null);
    }
}

function anchorPoint(target, side) {
    const [x,y] = anchors[side];
    return new Point(x*target.width,y*target.height).transform(target.calcTransformMatrix());
}

function findAnchor(canvas, point) {
    if (!canvas) return;
    const radius = 12 / canvas.getZoom();
    const targets = canvas.getObjects().filter(layer =>
        layer.visible && !layer.locked && !layer.canvasBackground && !(layer instanceof Connector));
    let nearest;
    for (const target of targets) {
        for (const side of Object.keys(anchors)) {
            const position = anchorPoint(target,side);
            const distance = position.distanceFrom(point);
            if (distance <= radius && (!nearest || distance < nearest.distance)) {
                nearest = {target,side,position,distance};
            }
        }
    }
    if (nearest) return nearest;
    const target = targets.findLast(layer => layer.containsPoint(point));
    if (!target) return;
    return Object.keys(anchors).map(side => {
        const position = anchorPoint(target,side);
        return {target,side,position,distance:position.distanceFrom(point)};
    }).sort((a,b) => a.distance-b.distance)[0];
}

function splitCurve({start,end,first,last}, t) {
    const a = start.lerp(first,t), b = first.lerp(last,t), c = last.lerp(end,t);
    const d = a.lerp(b,t), e = b.lerp(c,t);
    return {a,c,d,e,point:d.lerp(e,t)};
}

export class Connector extends Polyline {
    constructor(points, options, {heads = ['none','none'], links = [null,null], curved = false, curves = []} = {}) {
        super(points, {...options,fill:null,objectCaching:false});
        this.heads = [...heads];
        this.links = [...links];
        this.curved = curved;
        this.curves = Array.from({length:points.length-1}, (_,index) => curves[index] ?? null);
        if (curved) {
            this.replacePoints(this.points);
            // A saved position already uses the curve's bounds.
            this.set({left:options.left ?? this.left,top:options.top ?? this.top});
        }
        this.updateControls();
    }

    segment(index) {
        const start = new Point(this.points[index]), end = new Point(this.points[index+1]);
        const custom = this.curves[index];
        if (custom) return {start,end,first:start.add(custom[0]),last:end.add(custom[1])};
        if (this.points.length === 2) {
            const chord = end.subtract(start);
            const bow = new Point(chord.y*.28, -chord.x*.28);
            return {start,end,first:start.lerp(end,1/3).add(bow),last:start.lerp(end,2/3).add(bow)};
        }
        const before = new Point(this.points[index-1] ?? start);
        const after = new Point(this.points[index+2] ?? end);
        return {start,end,first:start.add(end.subtract(before).scalarDivide(6)),
            last:end.subtract(after.subtract(start).scalarDivide(6))};
    }

    _calcDimensions() {
        const bounds = super._calcDimensions();
        if (!this.curved || !this.curves) return bounds;
        const points = [...this.points];
        for (let i = 0; i < this.points.length-1; i++) {
            const {first,last} = this.segment(i);
            points.push(first,last);
        }
        const box = util.makeBoundingBoxFromPoints(points);
        return {...bounds,...box,pathOffset:new Point(box.left+box.width/2,box.top+box.height/2)};
    }

    viewportPoint(point) {
        return point.subtract(this.pathOffset).transform(this.calcTransformMatrix()).transform(this.getViewportTransform());
    }

    updateControls() {
        this.controls = controlsUtils.createPolyControls(this);
        for (const [end, index] of [0,this.points.length-1].entries()) {
            const control = this.controls['p' + index];
            const reshape = control.actionHandler;
            control.actionHandler = (event, transform, x, y) => {
                const parent = this.group?.calcTransformMatrix();
                const local = new Point(x,y);
                const snap = event.altKey ? null : findAnchor(this.canvas,parent ? local.transform(parent) : local);
                this.links[end] = snap ? {id:snap.target.layerId ??= newLayerId(), side:snap.side} : null;
                const point = snap ? (parent ? snap.position.transform(util.invertTransform(parent)) : snap.position) : local;
                return reshape(event,transform,point.x,point.y);
            };
        }
        for (let index = 0; index < this.points.length-1; index++) {
            if (this.curved) {
                for (const [handle, key] of ['first','last'].entries()) {
                    this.controls[`curve-${index}-${handle}`] = new Control({
                        actionName:'modifyPoly', cursorStyle:'move',
                        positionHandler:() => this.viewportPoint(this.segment(index)[key]),
                        actionHandler:(_, _transform, x, y) => {
                            const {start,end,first,last} = this.segment(index);
                            const point = new Point(x,y).transform(util.invertTransform(this.calcOwnMatrix())).add(this.pathOffset);
                            this.curves[index] = handle === 0 ? [point.subtract(start),last.subtract(end)]
                                : [first.subtract(start),point.subtract(end)];
                            this.replacePoints(this.points);
                            return true;
                        },
                        render:(ctx,x,y,style,object) => {
                            const segment = this.segment(index);
                            const knot = this.viewportPoint(handle === 0 ? segment.start : segment.end);
                            ctx.save();
                            ctx.strokeStyle = '#5c9dff';
                            ctx.beginPath();
                            ctx.moveTo(knot.x,knot.y);
                            ctx.lineTo(x,y);
                            ctx.stroke();
                            ctx.restore();
                            controlsUtils.renderCircleControl.call(this.controls[`curve-${index}-${handle}`],
                                ctx,x,y,{...style,cornerColor:'#8abaff'},object);
                        },
                    });
                }
            }
            this.controls['bend-' + index] = new Control({
                cursorStyle:'copy', sizeX:12, sizeY:12,
                getVisibility:() => this.points.length < connectorPointLimit
                    && this.viewportPoint(new Point(this.points[index])).distanceFrom(
                        this.viewportPoint(new Point(this.points[index+1]))) >= 56,
                positionHandler:() => {
                    const segment = this.segment(index);
                    return this.viewportPoint(this.curved ? splitCurve(segment,.5).point : segment.start.lerp(segment.end));
                },
                actionHandler:() => false,
                mouseUpHandler:event => {
                    if (!this.changeBends(true,index)) return false;
                    this.canvas?.fire('object:modified',{e:event,target:this});
                    return true;
                },
                render(ctx,x,y) {
                    ctx.save();
                    ctx.fillStyle = '#1864c8';
                    ctx.beginPath();
                    ctx.arc(x,y,6,0,Math.PI*2);
                    ctx.fill();
                    ctx.strokeStyle = 'white';
                    ctx.beginPath();
                    ctx.moveTo(x-3,y);
                    ctx.lineTo(x+3,y);
                    ctx.moveTo(x,y-3);
                    ctx.lineTo(x,y+3);
                    ctx.stroke();
                    ctx.restore();
                },
            });
        }
        this.setCoords();
    }

    setCurved(curved) {
        this.curved = curved;
        this.replacePoints(this.points);
        this.updateControls();
    }
    replacePoints(points) {
        const previous = this.pathOffset;
        const matrix = this.calcOwnMatrix();
        this.set('points',points);
        this.setDimensions();
        const shift = this.pathOffset.subtract(previous).transform(matrix,true);
        this.set({left:this.left+shift.x,top:this.top+shift.y,dirty:true});
        this.setCoords();
    }

    snapEndpoints(targets) {
        const points = [...this.points];
        let changed = false;
        for (const [end, index] of [0,points.length-1].entries()) {
            const link = this.links[end];
            if (!link) continue;
            const target = targets.get(link.id);
            if (!target || target instanceof Connector) {
                this.links[end] = null;
                continue;
            }
            const position = anchorPoint(target,link.side)
                .transform(util.invertTransform(this.calcTransformMatrix())).add(this.pathOffset);
            if (position.distanceFrom(points[index]) < .001) continue;
            points[index] = position;
            changed = true;
        }
        if (changed) this.replacePoints(points);
    }

    changeBends(add, segmentIndex) {
        const points = [...this.points];
        if (add) {
            if (points.length >= connectorPointLimit) return false;
            if (segmentIndex === undefined) {
                let longest = -1;
                for (let index = 0; index < points.length-1; index++) {
                    const distance = new Point(points[index]).distanceFrom(points[index+1]);
                    if (distance > longest) [longest,segmentIndex] = [distance,index];
                }
            }
            const segment = this.segment(segmentIndex);
            if (this.curved) {
                for (const neighbor of [segmentIndex-1,segmentIndex+1]) {
                    if (neighbor < 0 || neighbor >= this.curves.length || this.curves[neighbor]) continue;
                    const {start,end,first,last} = this.segment(neighbor);
                    this.curves[neighbor] = [first.subtract(start),last.subtract(end)];
                }
                const {a,c,d,e,point} = splitCurve(segment,.5);
                this.curves.splice(segmentIndex,1,[a.subtract(segment.start),d.subtract(point)],
                    [e.subtract(point),c.subtract(segment.end)]);
                points.splice(segmentIndex+1,0,point);
            } else {
                this.curves.splice(segmentIndex,1,null,null);
                points.splice(segmentIndex+1,0,segment.start.lerp(segment.end));
            }
        } else {
            if (points.length <= 2) return false;
            this.curves.splice(points.length-3,2,null);
            points.splice(points.length-2,1);
        }
        this.replacePoints(points);
        this.updateControls();
        return true;
    }

    headPaths() {
        const endpoint = (end, index) => {
            const head = this.heads[end];
            if (head === 'none') return;
            const tip = new Point(this.points[index]).subtract(this.pathOffset);
            const r = Math.max(3,this.strokeWidth*1.6);
            const {x,y} = tip;
            if (head === 'circle') return `M ${x-r} ${y} a ${r} ${r} 0 1 0 ${2*r} 0 a ${r} ${r} 0 1 0 ${-2*r} 0 Z`;
            if (head === 'square') return `M ${x-r} ${y-r} h ${2*r} v ${2*r} h ${-2*r} Z`;
            const segment = this.curved ? this.segment(end === 0 ? 0 : this.points.length-2) : null;
            const candidates = this.points.slice();
            if (end === 1) candidates.reverse();
            candidates.shift();
            if (segment) candidates.unshift(end === 0 ? segment.first : segment.last);
            for (const candidate of candidates) {
                const delta = new Point(candidate).subtract(this.points[index]);
                const length = Math.hypot(delta.x,delta.y);
                if (!length) continue;
                const direction = delta.scalarMultiply(1/length);
                const base = tip.add(direction.scalarMultiply(Math.min(length,r*2.5)));
                const wing = new Point(-direction.y*r,direction.x*r);
                const a = base.add(wing), b = base.subtract(wing);
                return `M ${x} ${y} L ${a.x} ${a.y} ${b.x} ${b.y} Z`;
            }
        };
        return [endpoint(0,0),endpoint(1,this.points.length-1)].filter(Boolean);
    }

    _render(ctx) {
        if (this.curved) {
            ctx.beginPath();
            const start = new Point(this.points[0]).subtract(this.pathOffset);
            ctx.moveTo(start.x,start.y);
            for (let i = 0; i < this.points.length-1; i++) {
                const {first,last,end} = this.segment(i);
                const a = first.subtract(this.pathOffset), b = last.subtract(this.pathOffset), c = end.subtract(this.pathOffset);
                ctx.bezierCurveTo(a.x,a.y,b.x,b.y,c.x,c.y);
            }
            this._renderPaintInOrder(ctx);
        } else super._render(ctx);
        if (!this.stroke) return;
        ctx.fillStyle = this.stroke;
        for (const path of this.headPaths()) ctx.fill(new Path2D(path));
    }

    _toSVG() {
        const point = p => `${p.x-this.pathOffset.x} ${p.y-this.pathOffset.y}`;
        let parts;
        if (this.curved) {
            let path = 'M ' + point(this.points[0]);
            for (let i = 0; i < this.points.length-1; i++) {
                const {first,last,end} = this.segment(i);
                path += ` C ${point(first)} ${point(last)} ${point(end)}`;
            }
            parts = ['<path ', 'COMMON_PARTS', `d="${path}" />\n`];
        } else parts = super._toSVG();
        if (!this.visible || !this.stroke) return parts;
        const fill = new Color(this.stroke).toRgba();
        for (const path of this.headPaths()) parts.push(`<path d="${path}" fill="${fill}" opacity="${this.opacity}" />\n`);
        return parts;
    }
}

export function updateConnectors(canvas) {
    const layers = allLayers(canvas.getObjects());
    const linked = layers.filter(layer => layer instanceof Connector && layer.links.some(Boolean));
    if (!linked.length) return;
    const targets = new Map(layers.filter(layer => layer.layerId).map(layer => [layer.layerId,layer]));
    for (const layer of linked) layer.snapEndpoints(targets);
}

export function readConnector(data, pointCount) {
    const {heads, links, curved = false, curves} = data ?? {};
    if (!Array.isArray(heads) || heads.length !== 2 || !heads.every(head => connectorHeads.includes(head))
        || !Array.isArray(links) || links.length !== 2 || !links.every(link =>
            link === null || (validLayerId(link?.id) && typeof link.side === 'string' && Object.hasOwn(anchors,link.side)))
        || typeof curved !== 'boolean'
        || (curves !== undefined && (!Array.isArray(curves) || curves.length !== pointCount-1
            || !curves.every(pair => pair === null || (Array.isArray(pair) && pair.length === 2 && pair.every(point =>
                point && [point.x,point.y].every(n => Number.isFinite(n) && Math.abs(n) <= 1000000))))))) {
        throw new Error('Invalid connector in image project.');
    }
    return {heads,links,curved,curves};
}
