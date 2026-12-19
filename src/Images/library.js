/** Searchable local design elements. Every inserted piece stays an editable layer. */
import { Rect, IText, Circle, loadSVGFromString, util } from 'fabric';
import { createElement } from 'lucide';
import { byId, fail, notify } from '../Shared/js/api.js';
import { shapes } from './catalog.js';

const textStyles = [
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

function readable(name) { return name.replace(/([a-z])([A-Z])/g, '$1 $2'); }

export function setupLibrary({add, size}) {
    const search = byId('librarySearch');
    const results = byId('libraryResults');
    const count = byId('libraryCount');
    let category = 'all';
    const items = [
        ...shapes.map(shape => ({...shape, type:'shapes'})),
        ...textStyles.map(style => ({name:style[0], category:'Text', type:'text', style})),
        ...components.map(component => ({name:component[0], category:'Components', type:'components', component})),
    ];

    async function insertShape(item) {
        const {width,height} = size();
        const side = Math.min(width,height) * .48;
        const element = createElement(item.icon);
        element.setAttribute('xmlns','http://www.w3.org/2000/svg');
        element.setAttribute('stroke',byId('color').value);
        element.setAttribute('fill','none');
        const {objects} = await loadSVGFromString(element.outerHTML);
        const layers = objects.filter(Boolean);
        if (!layers.length) throw new Error('Unable to add this shape.');
        const scale = side/24;
        const matrix = [scale,0,0,scale,(width-side)/2,(height-side)/2];
        for (const [index, layer] of layers.entries()) {
            layer.set({fill:null, stroke:byId('color').value});
            util.addTransformToObject(layer,matrix);
            layer.label = item.name + (layers.length > 1 ? ' ' + (index+1) : '');
            layer.setCoords();
        }
        if (add(layers)) notify(item.name + ' added. Select a layer to edit it.');
    }

    function insertText(item) {
        const {width,height} = size();
        const [,text,fontFamily,fontWeight,fontStyle] = item.style;
        const object = new IText(text, {left:width/2,top:height/2,originX:'center',originY:'center',
            fontFamily,fontWeight,fontStyle,fontSize:Math.max(8,Math.min(height*.15,120)),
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
        if (add(layers)) notify(item.name + ' added as editable layers.');
    }

    function render() {
        const query = search.value.trim().toLocaleLowerCase();
        const filtered = items.filter(item => (category === 'all' || item.type === category) &&
            (item.name + ' ' + item.category).toLocaleLowerCase().includes(query));
        count.textContent = filtered.length + (filtered.length === 1 ? ' result' : ' results');
        results.replaceChildren();
        if (!filtered.length) {
            const empty = document.createElement('p');
            empty.className = 'libraryEmpty';
            empty.textContent = 'No elements found. Try another search.';
            results.append(empty);
            return;
        }
        for (const item of filtered) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'libraryItem';
            button.title = 'Add ' + item.name;
            button.setAttribute('aria-label','Add ' + item.name);
            const preview = document.createElement('span');
            preview.className = 'libraryPreview ' + item.type;
            if (item.icon) preview.append(createElement(item.icon, {'aria-hidden':'true'}));
            else if (item.style) {
                preview.textContent = 'Aa';
                preview.style.fontFamily = item.style[2];
                preview.style.fontWeight = item.style[3];
                preview.style.fontStyle = item.style[4];
            } else {
                const chip = document.createElement('span');
                chip.textContent = item.component[1];
                chip.style.backgroundColor = item.component[2];
                preview.append(chip);
            }
            const label = document.createElement('span');
            label.className = 'libraryLabel';
            label.textContent = readable(item.name);
            button.append(preview,label);
            button.onclick = async () => {
                button.disabled = true;
                try {
                    if (item.icon) await insertShape(item);
                    else if (item.style) insertText(item);
                    else insertComponent(item);
                } catch (error) { fail(error); }
                finally { button.disabled = false; }
            };
            results.append(button);
        }
    }
    search.addEventListener('input', render);
    for (const tab of document.querySelectorAll('[data-library]')) tab.onclick = () => {
        category = tab.dataset.library;
        for (const other of document.querySelectorAll('[data-library]')) {
            other.setAttribute('aria-pressed', String(other === tab));
        }
        render();
    };
    render();
}
