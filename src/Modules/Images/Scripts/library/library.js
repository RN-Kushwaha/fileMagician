/** Searchable local design elements. Every inserted piece stays an editable layer. */
import { Rect, IText, Circle, Group, loadSVGFromString, util } from 'fabric';
import { createElement, Ellipse, Minus, MoveRight, RectangleHorizontal, Trash2, Triangle } from 'lucide';
import { byId, fail, notify } from '../../../../Shared/Scripts/api.js';
import { shapes } from './catalog.js';
import { iconCollections } from './iconCollections.js';
import { shapeCollections } from './shapeCollections.js';
import { groupAsset, raster, restoreProject } from '../project.js';
import { presets, presetLayer, presetPreview } from './presets.js';
import { readIcons, readPresets, removeIcon, removePreset, saveIcon, savePreset } from './userLibrary.js';
import { canFillShape, closedShapeElement, shapePaint, styleShapePreview } from '../canvas/shapeFinish.js';
import { Connector } from '../canvas/connectors.js';

const textStyles = [
    ['Display','Make it count','Arial','bold','normal',1.4],
    ['Heading','Make a statement','Arial','bold','normal'],
    ['Subheading','Add a subheading','Arial','normal','normal'],
    ['Body text','Write your story here','Arial','normal','normal'],
    ['Editorial','The Journal','Georgia','normal','normal'],
    ['Classic serif','Timeless design','Georgia','bold','normal'],
    ['Italic quote','“Your words here”','Georgia','normal','italic'],
    ['Modern','MODERN TYPE','Verdana','bold','normal'],
    ['Minimal','less is more','Verdana','normal','normal'],
    ['Typewriter','A little note','Courier New','normal','normal'],
    ['Code','<create />','Courier New','bold','normal'],
    ['News','THE DAILY','Times New Roman','bold','normal'],
    ['Signature','Your signature','Times New Roman','normal','italic'],
    ['Caption','A note about this image','Arial','normal','normal',.65],
    ['Overline','FIELD NOTES','Verdana','bold','normal',.65],
    ['Number','01','Arial','bold','normal',1.6],
    ['Small print','Terms and details','Georgia','normal','normal',.6],
];

const textCollections = [
    ['Display', [
        ['Hero title','Build something','Arial','bold','normal',1.7],
        ['Condensed headline','ON THE RECORD','Verdana','bold','normal',1.25],
        ['Editorial masthead','The Sunday Edit','Georgia','bold','normal',1.45],
        ['Numbered chapter','CHAPTER 01','Courier New','bold','normal',1.15],
        ['Statement','A fresh start','Times New Roman','bold','italic',1.35],
    ]],
    ['Editorial', [
        ['Article lead','Every story starts somewhere','Georgia','normal','normal',.9],
        ['Byline','By Alex Morgan','Georgia','normal','italic',.72],
        ['Section kicker','ON LOCATION','Verdana','bold','normal',.65],
        ['Photo credit','Photo by the studio','Arial','normal','italic',.65],
        ['Attribution','A note from the editor','Times New Roman','normal','italic',.85],
    ]],
    ['Labels', [
        ['Data value','98.5%','Arial','bold','normal',1.45],
        ['Metric caption','MONTHLY TOTAL','Verdana','bold','normal',.7],
        ['Timestamp','09:41 AM','Courier New','normal','normal',.8],
        ['Price','$24.00','Arial','bold','normal',1.2],
        ['Watermark credit','© Your studio','Arial','normal','normal',.65],
    ]],
];

const components = [
    ['Primary button','Get started','#4f46e5','button'],
    ['Dark button','Learn more','#1f2937','button'],
    ['Success button','Continue','#15803d','button'],
    ['Alert button','Take action','#b91c1c','button'],
    ['Sale badge','SALE','#dc2626','badge'],
    ['New badge','NEW','#4f46e5','badge'],
    ['Featured badge','FEATURED','#0f766e','badge'],
    ['Offer badge','50% OFF','#c2410c','badge'],
    ['Title card','Your headline','#1e293b','card'],
    ['Quote card','“Your quote here”','#7c3aed','card'],
    ['Social card','Follow along','#db2777','card'],
    ['Announcement','ANNOUNCEMENT','#0369a1','card'],
    ['Info callout','Helpful information','#2563eb','card'],
    ['Success callout','All done!','#15803d','card'],
    ['Warning callout','Please note','#b45309','card'],
    ['Profile card','Your name','#475569','profile'],
];
const componentFamily = {button:'Buttons', badge:'Badges', card:'Cards', profile:'Cards'};
const titles = {shapes:'Shapes', icons:'Icons', imported:'Custom icons', text:'Text', components:'Components'};
const primitives = [
    {name:'Rectangle', category:'Shapes', icon:RectangleHorizontal},
    {name:'Ellipse', category:'Shapes', icon:Ellipse},
    {name:'Triangle', category:'Shapes', icon:Triangle},
    {name:'Line', category:'Lines', icon:Minus},
    {name:'Arrow', category:'Arrows', icon:MoveRight},
];
const shapeItems = [
    ...primitives.map(shape => ({...shape, primitive:shape.name})),
    ...shapeCollections,
    ...shapes.filter(shape => shape.category !== 'Icons'),
].map(shape => ({...shape,type:'shapes'}));
const shapeVariants = shapeItems.flatMap(shape => {
    if (shape.category === 'Arrows') return [];
    const filled = shape.icon.some(([tag,attributes]) => closedShapeElement(tag,attributes.d));
    return (filled ? ['Bold','Tinted','Solid'] : ['Bold']).map(label => ({
        ...shape,name:shape.name + ' · ' + label,finish:label.toLowerCase(),
    }));
});
const lineIcon = [['path', {d:'M2 12h20', key:'line'}]];
const lineItems = [
    ['Thin line', 1],
    ['Medium line', 3],
    ['Thick line', 6],
    ['Extra-thick line', 12],
    ['Dashed line', 2, [6,4]],
    ['Dotted line', 2, [0,5]],
    ['Dash-dot line', 2, [6,4,0,4]],
].map(([name, width, dash]) => ({
    name, category:'Lines', type:'shapes', primitive:'Line', icon:lineIcon, lineStyle:{name,width,dash},
}));
const connectorItems = [
    {name:'Straight connector', icon:Minus, connector:[[0,.5],[1,.5]]},
    {name:'Elbow connector', icon:[['path', {d:'M2 6h10v12h10',key:'elbow'}]], connector:[[0,0],[.5,0],[.5,1],[1,1]]},
    {name:'Arrow connector', icon:MoveRight, connector:[[0,.5],[1,.5]], heads:['none','arrow']},
    {name:'Curved connector', icon:[['path', {d:'M2 18C5 3 19 3 22 18',key:'curve'}]], connector:[[0,.5],[1,.5]], curved:true},
].map(item => ({...item,category:'Connectors',type:'shapes'}));

export function setupLibrary({add, addShape, size, onCategory}) {
    const search = byId('librarySearch');
    const family = byId('libraryFamily');
    const results = byId('libraryResults');
    const count = byId('libraryCount');
    const addButton = byId('libraryAdd');
    const finish = byId('libraryFinish');
    let customIcons = [];
    let customPresets = [];
    let category = 'shapes';
    const items = [
        ...shapeItems,
        ...lineItems,
        ...connectorItems,
        ...shapeVariants,
        ...shapes.filter(shape => shape.category === 'Icons').map(shape => ({...shape, category:'Symbols', type:'icons'})),
        ...iconCollections.map(icon => ({...icon, type:'icons'})),
        ...textStyles.map(style => ({name:style[0], category:'Styles', type:'text', style})),
        ...textCollections.flatMap(([category,styles]) => styles.map(style => ({name:style[0],category,type:'text',style}))),
        ...components.map(component => ({name:component[0], category:componentFamily[component[3]], type:'components', component})),
        ...presets.map(preset => ({...preset, type:'components', preset})),
    ];
    const itemFinish = item => item.type === 'shapes' ? (item.finish ?? (finish.value === 'all' ? 'outline' : finish.value)) : 'outline';

    function renderFamilies() {
        const families = new Set(items.filter(item => item.type === category).map(item => item.category));
        if (category === 'icons') families.add('Imported');
        if (category === 'text' || category === 'components') families.add('Saved');
        family.replaceChildren(new Option('All ' + category, ''),
            ...Array.from(families, name => new Option(name, name)));
        family.hidden = families.size < 2;
    }

    async function insertShape(item) {
        const {width,height} = size();
        const side = Math.min(width,height) * .48;
        const ink = byId('color').value;
        const element = createElement(item.icon);
        element.setAttribute('xmlns','http://www.w3.org/2000/svg');
        element.setAttribute('stroke',ink);
        element.setAttribute('fill','none');
        const {objects} = await loadSVGFromString(element.outerHTML);
        const layers = objects.filter(Boolean);
        if (!layers.length) throw new Error('Unable to add this shape.');
        const scale = side/24;
        const matrix = [scale,0,0,scale,(width-side)/2,(height-side)/2];
        for (const [index, layer] of layers.entries()) {
            layer.set(shapePaint(ink,layer.strokeWidth,itemFinish(item),canFillShape(layer)));
            util.addTransformToObject(layer,matrix);
            layer.label = item.name + (layers.length > 1 ? ' ' + (index+1) : '');
            layer.setCoords();
        }
        add([groupAsset(layers,item.name)]);
    }

    function insertText(item) {
        const {width,height} = size();
        const [,text,fontFamily,fontWeight,fontStyle,multiplier = 1] = item.style;
        const object = new IText(text, {left:width/2,top:height/2,originX:'center',originY:'center',
            fontFamily,fontWeight,fontStyle,fontSize:Math.max(5,Math.min(height*.15*multiplier,120)),
            fill:byId('color').value,label:item.name});
        object.scale(Math.min(1,width*.85/object.width,height*.7/object.height));
        add([object]);
    }

    function insertComponent(item) {
        const {width,height} = size();
        const [,text,color,kind] = item.component;
        const w = width * (kind === 'button' ? .48 : kind === 'badge' ? .36 : .72);
        const h = height * (kind === 'button' ? .16 : kind === 'badge' ? .18 : .42);
        const left = width/2, top = height/2;
        const background = new Rect({left,top,width:w,height:h,originX:'center',originY:'center',
            rx:Math.min(w,h)*.12,ry:Math.min(w,h)*.12,fill:color,label:item.name + ' background'});
        const caption = new IText(text,{left,top,originX:'center',originY:'center',
            fill:'#ffffff',fontFamily:'Arial',fontWeight:'bold',fontSize:Math.max(5,Math.min(h*.30,80)),label:item.name + ' text'});
        caption.scale(Math.min(1,w*.82/caption.width));
        const layers = [background,caption];
        if (kind === 'profile') {
            caption.set({top:top+h*.23});
            layers.splice(1,0,new Circle({left,top:top-h*.12,originX:'center',originY:'center',
                radius:Math.min(h*.18,w*.15),fill:'#ffffff',opacity:.8,label:'Profile placeholder'}));
        }
        add([groupAsset(layers,item.name)]);
    }

    async function insertCustom(icon) {
        const {width,height} = size();
        const {scene} = icon;
        const objects = scene && await restoreProject(scene);
        const object = objects ? (icon.type ? objects[0] : new Group(objects)) : await raster(icon.data);
        const fit = Math.min(width / (scene?.width ?? object.width), height / (scene?.height ?? object.height));
        const scale = icon.type ? Math.min(1,fit * .78) : fit * .48;
        if (scene) {
            // Center the SVG viewport and preserve the original position of the artwork inside it.
            util.addTransformToObject(object,[scale,0,0,scale,(width-scene.width*scale)/2,(height-scene.height*scale)/2]);
        } else {
            object.scale(scale);
            object.set({left:width/2,top:height/2,originX:'center',originY:'center'});
        }
        object.label = icon.name;
        object.setCoords();
        add([object]);
    }

    function assetButton(item) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'libraryItem';
        button.title = 'Add ' + item.name;
        button.setAttribute('aria-label','Add ' + item.name);
        if (item.primitive && !item.finish && !item.lineStyle) button.dataset.shape = item.primitive;
        const preview = document.createElement('span');
        preview.className = 'libraryPreview ' + (item.preset ? 'libraryPreset' : item.type);
        preview.setAttribute('aria-hidden', 'true');
        if (item.custom) {
            if (item.custom.type) preview.classList.add('librarySavedPreview');
            const img = document.createElement('img');
            img.alt = '';
            img.src = item.custom.data;
            preview.append(img);
        } else if (item.icon) {
            const svg = createElement(item.icon, {'aria-hidden':'true'});
            if (item.lineStyle) {
                svg.style.strokeWidth = item.lineStyle.width;
                if (item.lineStyle.dash) svg.setAttribute('stroke-dasharray', item.lineStyle.dash.join(' '));
            } else if (item.type === 'shapes') styleShapePreview(svg,itemFinish(item));
            preview.append(svg);
        }
        else if (item.style) {
            preview.textContent = item.style[1];
            preview.style.fontSize = (11 * (item.style[5] ?? 1)) + 'px';
            preview.style.fontFamily = item.style[2];
            preview.style.fontWeight = item.style[3];
            preview.style.fontStyle = item.style[4];
        } else if (item.preset) preview.append(presetPreview(item.preset));
        else {
            const chip = document.createElement('span');
            chip.textContent = item.component[1];
            chip.style.backgroundColor = item.component[2];
            preview.append(chip);
        }
        button.append(preview);
        button.onclick = async () => {
            button.disabled = true;
            try {
                if (item.custom) await insertCustom(item.custom);
                else if (item.connector) {
                    const {width,height} = size();
                    const points = item.connector.map(([x,y]) => ({x:width*(.25+x*.5),y:height*(.4+y*.2)}));
                    add([new Connector(points, {label:item.name,stroke:byId('color').value,strokeWidth:3,strokeLineJoin:'round',
                        strokeLineCap:'round'}, {heads:item.heads,curved:item.curved})]);
                } else if (item.primitive) addShape(item.primitive,itemFinish(item),item.lineStyle);
                else if (item.icon) await insertShape(item);
                else if (item.style) insertText(item);
                else if (item.preset) add([presetLayer(item.preset,size())]);
                else insertComponent(item);
            } catch (error) { fail(error); }
            finally { button.disabled = false; }
        };
        if (!item.custom) return button;
        const entry = document.createElement('div');
        entry.className = 'libraryCustom';
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'libraryRemove';
        remove.title = 'Remove ' + item.name + ' from library';
        remove.setAttribute('aria-label',remove.title);
        remove.append(createElement(Trash2, {'aria-hidden':'true'}));
        remove.onclick = async () => {
            remove.disabled = true;
            try {
                if (item.custom.type) customPresets = await removePreset(item.custom.id);
                else customIcons = await removeIcon(item.custom.id);
                render();
                const next = results.querySelector('.libraryCustom .libraryItem');
                (next ?? (category === 'icons' ? addButton : search)).focus();
            } catch (error) { fail(error); }
            finally { remove.disabled = false; }
        };
        entry.append(button,remove);
        return entry;
    }

    function render() {
        const query = search.value.trim().toLocaleLowerCase();
        const global = query && !family.value;
        const grouped = global || (category === 'icons' && customIcons.length > 0 && !family.value);
        const localItems = [
            ...customIcons.map(custom => ({name:custom.name, category:'Imported', type:'icons', custom})),
            ...customPresets.map(custom => ({name:custom.name, category:'Saved', type:custom.type, custom})),
        ];
        const filtered = [...localItems, ...items].filter(item =>
            (finish.value === 'all' || !item.finish) &&
            (global || (item.type === category && (!family.value || item.category === family.value))) &&
            (item.name + ' ' + item.category + ' ' + item.type + ' ' + (item.style?.[1] ?? '')).toLocaleLowerCase().includes(query));
        results.dataset.category = category;
        results.toggleAttribute('data-grouped',grouped);
        count.textContent = filtered.length + (filtered.length === 1 ? ' result' : ' results');
        results.replaceChildren();
        results.scrollTop = 0;
        if (!filtered.length) {
            const empty = document.createElement('p');
            empty.className = 'libraryEmpty';
            empty.textContent = category === 'icons' && family.value === 'Imported' && !query
                ? 'Import a PNG or SVG to reuse it across images.'
                : family.value === 'Saved' && !query ? 'Save a preset from the layer inspector.' : 'No matching assets.';
            results.append(empty);
            return;
        }
        if (!grouped) {
            results.append(...filtered.map(assetButton));
            return;
        }
        for (const [key,title] of Object.entries(titles)) {
            const matches = filtered.filter(item => (item.category === 'Imported' ? 'imported' : item.type) === key);
            if (!matches.length) continue;
            const section = document.createElement('section');
            section.className = 'libraryGroup';
            const heading = document.createElement('h4');
            heading.textContent = title;
            const grid = document.createElement('div');
            grid.className = 'libraryGroupItems';
            grid.dataset.category = key;
            grid.append(...matches.map(assetButton));
            section.append(heading,grid);
            results.append(section);
        }
    }
    search.addEventListener('input', render);
    family.addEventListener('change', render);
    finish.onchange = () => {
        const scroll = results.scrollTop;
        render();
        results.scrollTop = scroll;
    };
    const tabs = document.querySelectorAll('[data-library]');
    function showCategory(next, filter = '') {
        category = next;
        finish.hidden = category !== 'shapes';
        search.value = '';
        onCategory(category);
        for (const tab of tabs) {
            tab.setAttribute('aria-pressed', String(tab.dataset.library === next));
        }
        renderFamilies();
        family.value = filter;
        render();
    }
    async function refreshPresets() {
        try {
            const saved = await readPresets();
            if (saved.length === customPresets.length && saved.every((item,index) => item.id === customPresets[index].id)) return;
            customPresets = saved;
            if (category === 'text' || category === 'components' || search.value) render();
        } catch {} // Built-in assets remain available if browser storage is blocked.
    }
    for (const tab of tabs) tab.onclick = () => {
        const next = tab.dataset.library;
        showCategory(next);
        if (next === 'text' || next === 'components') refreshPresets();
    };
    renderFamilies();
    render();
    readIcons().then(icons => {
        customIcons = icons;
        if (category === 'icons' || search.value) render();
    }).catch(() => {}); // Built-in assets remain available if browser storage is blocked.
    refreshPresets();
    window.addEventListener('focus',refreshPresets);
    return {async addPreset(name, type, scene) {
        customPresets = await savePreset(name,type,scene);
        showCategory(type,'Saved');
        notify('Saved ' + name + ' to your library.');
    }, async importIcon(file) {
        addButton.disabled = true;
        try {
            customIcons = await saveIcon(file);
            if (category === 'icons') {
                search.value = '';
                family.value = 'Imported';
            }
            render();
            notify('Icon added to your library.');
        } finally { addButton.disabled = false; }
    }};
}
