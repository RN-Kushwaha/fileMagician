import { defaultImageStyle, imageFits, imagePositions, readImageStyle } from './imageStyle.js';

export function addImageStyleControls(parent,block,remember,changed,open = true) {
    const group = document.createElement('details');
    group.className = 'builderSettingsGroup';
    const heading = document.createElement('summary');
    heading.textContent = 'Image appearance';
    group.open = open;
    group.append(heading);
    parent.append(group);

    function change(key,value) {
        block.imageStyle = readImageStyle({...block.imageStyle,[key]:value});
        changed();
    }
    const style = readImageStyle(block.imageStyle) ?? defaultImageStyle;
    const background = document.createElement('label');
    background.className = 'inspectorCheck';
    const toggle = document.createElement('input');
    toggle.type = 'checkbox';
    toggle.checked = style.background;
    toggle.onchange = () => {
        remember();
        change('background',toggle.checked);
        parallax.hidden = !toggle.checked;
    };
    background.append(toggle,'Use as block background');
    group.append(background);
    const controls = document.createElement('div');
    controls.className = 'inspectorSettings builderColors';
    group.append(controls);
    function field(key,title,type,options = {}) {
        const label = document.createElement('label');
        label.className = 'inspectorField';
        const caption = document.createElement('span');
        caption.textContent = title;
        const input = document.createElement(type === 'select' ? 'select' : 'input');
        if (type === 'select') input.append(...Object.entries(options).map(([value,name]) => new Option(name,value)));
        else Object.assign(input,{type,...options});
        input.value = style[key] ?? '';
        if (type === 'color' && !style[key]) input.value = '#cbd5e1';
        input.onfocus = remember;
        input.oninput = () => {
            if (input.validity.valid) change(key,type === 'number' ? (input.value === '' ? null : input.valueAsNumber) : input.value);
        };
        label.append(caption,input);
        controls.append(label);
        return label;
    }
    field('fit','Fit','select',imageFits);
    field('position','Focal position','select',imagePositions);
    field('height','Height (px)','number',{min:40,max:1200,placeholder:'Auto'});
    field('opacity','Opacity (%)','number',{min:0,max:100});
    field('padding','Padding (px)','number',{min:0,max:100,placeholder:'Default'});
    field('radius','Corner radius (px)','number',{min:0,max:160,placeholder:'Theme'});
    field('borderWidth','Border width (px)','number',{min:0,max:32,placeholder:'0'});
    field('borderColor','Border color','color');
    const parallax = field('parallax','Parallax strength (%)','number',{min:0,max:100});
    parallax.hidden = !style.background;
}
