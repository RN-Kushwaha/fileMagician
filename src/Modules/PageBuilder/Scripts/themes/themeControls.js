import { generateGradient, gradientPresets } from '../presets/gradientPresets.js';
import { buttonStyles, themeVariables } from '../layouts/layout.js';
import { blockGradients, buttonSizes, gradientCss, paddingLimit, readGradient, readTheme, skins, themeColors, typefaces,
    themeGradients, themeSizes } from './theme.js';

function field(title, type) {
    const label = document.createElement('label');
    label.className = 'inspectorField';
    const caption = document.createElement('span');
    caption.textContent = title;
    const input = document.createElement('input');
    input.type = type;
    label.append(caption,input);
    return {label,input};
}

function group(parent, title, open = false) {
    const details = document.createElement('details');
    details.className = 'builderSettingsGroup';
    details.open = open;
    const summary = document.createElement('summary');
    summary.textContent = title;
    details.append(summary);
    parent.append(details);
    return details;
}

function gradients(parent, options, read, write, accent, remember, inherit = () => null) {
    const defaults = () => ({start:accent(),end:'#7344a5',angle:120});
    const select = (title, items) => {
        const {label,input} = field(title,'text');
        const control = document.createElement('select');
        control.setAttribute('aria-label',title);
        control.append(...Object.entries(items).map(([id,name]) => new Option(name,id)));
        input.replaceWith(control);
        return {label,control};
    };
    const targets = document.createElement('div');
    targets.className = 'builderGradientTargets';
    const target = select('Gradient target',options);
    const preview = document.createElement('div');
    preview.className = 'builderGradientPreview';
    preview.setAttribute('aria-label','Gradient preview');
    preview.setAttribute('role','img');
    const type = select('Gradient type',{linear:'Linear',radial:'Radial'});
    const settings = document.createElement('div');
    settings.className = 'inspectorSettings';
    const start = field('Start color','color');
    const end = field('End color','color');
    const angle = field('Angle (°)','number');
    Object.assign(angle.input,{min:0,max:360,step:1});
    const middle = field('Middle color','color');
    const includeMiddle = field('Add middle color','checkbox');
    includeMiddle.label.className = 'inspectorCheck';
    includeMiddle.label.prepend(includeMiddle.input);
    settings.append(type.label,angle.label,start.label,middle.label,end.label);

    const gallery = group(parent,'Gradient presets',true);
    gallery.classList.add('builderGradientGallery');
    const swatches = document.createElement('div');
    swatches.className = 'builderGradientSwatches';
    const generate = document.createElement('button');
    generate.type = 'button';
    generate.textContent = 'Generate gradient';
    const toolbar = document.createElement('div');
    toolbar.className = 'compactToolbar builderGradientCommands';
    toolbar.append(generate);
    gallery.append(swatches,toolbar);
    gallery.before(targets,target.label,preview,settings,includeMiddle.label);
    const toggles = Object.entries(options).map(([key,name]) => {
        const {label,input} = field(name,'checkbox');
        label.className = 'inspectorCheck';
        label.prepend(input);
        targets.append(label);
        input.onchange = () => {
            target.control.value = key;
            set(input.checked ? inherit(key) ?? defaults() : null);
        };
        return [key,input];
    });

    let gradient;
    function paint() {
        preview.style.backgroundImage = gradientCss(gradient);
        for (const [key,input] of toggles) input.checked = !!read(key);
    }
    function sync() {
        gradient = read(target.control.value) ?? inherit(target.control.value) ?? defaults();
        type.control.value = gradient.type ?? 'linear';
        angle.input.value = gradient.angle;
        angle.label.hidden = type.control.value === 'radial';
        start.input.value = gradient.start;
        end.input.value = gradient.end;
        middle.input.value = gradient.middle ?? gradient.start;
        includeMiddle.input.checked = !!gradient.middle;
        middle.label.hidden = !gradient.middle;
        paint();
    }
    function set(value) {
        remember();
        write(target.control.value,value);
        sync();
    }
    for (const {name,gradient} of gradientPresets) {
        const button = document.createElement('button');
        button.type = 'button';
        button.style.backgroundImage = gradientCss(gradient);
        button.setAttribute('aria-label','Use ' + name + ' gradient');
        button.title = name;
        button.onclick = () => set({...gradient});
        swatches.append(button);
    }
    target.control.onchange = sync;
    generate.onclick = () => set(generateGradient(gradient));
    type.control.onchange = () => {
        const value = {...gradient,type:type.control.value};
        set(readGradient(value));
    };
    includeMiddle.input.onchange = () => {
        const value = {...gradient};
        if (includeMiddle.input.checked) value.middle = middle.input.value;
        else delete value.middle;
        set(value);
    };
    for (const [property,{input}] of Object.entries({start,middle,end,angle})) {
        input.onfocus = remember;
        input.oninput = () => {
            if (!input.validity.valid || input.value === '') return;
            gradient = {...gradient,[property]:property === 'angle' ? input.valueAsNumber : input.value};
            write(target.control.value,gradient);
            paint();
        };
        input.onblur = sync;
    }
    return sync;
}

function paddingFields(parent, title, read, write, remember) {
    const row = document.createElement('div');
    row.className = 'inspectorSettings builderColors';
    const fields = Object.entries({block:'vertical',inline:'horizontal'}).map(([axis,direction]) => {
        const {label,input} = field(`${title} ${direction} padding (px)`,'number');
        Object.assign(input,{min:0,max:paddingLimit,step:1});
        input.onfocus = remember;
        input.oninput = () => {
            if (input.validity.valid) write(axis,input.value === '' ? null : input.valueAsNumber);
        };
        input.onblur = () => sync();
        row.append(label);
        return [axis,input];
    });
    parent.append(row);
    function sync() {
        const {values,defaults} = read();
        for (const [axis,input] of fields) {
            input.value = values?.[axis] ?? '';
            input.placeholder = defaults?.[axis] ?? 'Default';
        }
    }
    return sync;
}

export function mountTheme(parent, skin, getTheme, setTheme, selectedBlock, remember, changed) {
    const options = Object.values(skins).map(preset => {
        const theme = readTheme(preset);
        const button = document.createElement('button');
        button.type = 'button';
        button.setAttribute('aria-label','Apply ' + preset.label + ' theme');
        const preview = document.createElement('span');
        preview.className = 'builderThemeSample';
        preview.style.cssText = themeVariables(theme);
        preview.setAttribute('aria-hidden','true');
        preview.textContent = 'Aa';
        button.append(preview,preset.label);
        button.onclick = () => {
            remember();
            setTheme(readTheme(preset));
            sync();
            changed();
        };
        skin.append(button);
        return {theme,button};
    });
    const syncFields = [];
    let paintSizes = () => {};
    function changeTheme(theme) {
        setTheme(theme);
        updateSkin();
        changed();
    }
    const typography = group(parent,'Typography');
    for (const [key,title] of [['headingTypeface','Heading font'],['bodyTypeface','Body font']]) {
        const {label,input} = field(title,'text');
        const select = document.createElement('select');
        if (key === 'headingTypeface') select.append(new Option('Use layout default',''));
        select.append(...Object.entries(typefaces).map(([id,value]) => new Option(value.label,id)));
        select.onchange = () => {
            remember();
            changeTheme({...getTheme(),[key]:select.value});
        };
        input.replaceWith(select);
        typography.append(label);
        syncFields.push(() => { select.value = getTheme()[key]; });
    }
    for (const [title, keys] of [
        ['Page and links',['accent','background','ink','link','linkHover','border']],
        ['Buttons',['button','buttonInk','buttonHover','buttonRadius','buttonBorder']],
        ['Cards',['card','cardHover','cardRadius','cardBorder']],
        ['Forms',['form','input','formRadius','formBorder']],
    ]) {
        const panel = group(parent,title,title === 'Page and links');
        if (title === 'Buttons') {
            const samples = document.createElement('div');
            samples.className = 'builderButtonSamples';
            const root = samples.attachShadow({mode:'open'});
            const style = document.createElement('style');
            style.textContent = buttonStyles + `
                :host{display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin-block:6px;font-size:16px}
                .button{max-inline-size:100%;margin:0;box-sizing:border-box;overflow-wrap:anywhere;cursor:pointer}
                .button[aria-pressed=true]{outline:1px solid var(--accent);outline-offset:2px}
                .button:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
            `;
            root.append(style);
            const buttons = Object.entries(buttonSizes).map(([size,{label}]) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'button';
                button.textContent = label;
                button.onclick = () => {
                    remember();
                    changeTheme({...getTheme(),buttonSize:size});
                    syncPadding();
                };
                root.append(button);
                return [size,button];
            });
            panel.append(samples);
            const syncPadding = paddingFields(panel,'Button',() => {
                const {buttonSize,buttonPadding} = getTheme();
                return {values:buttonPadding[buttonSize],defaults:buttonSizes[buttonSize]};
            },(axis,value) => {
                const theme = getTheme();
                const {buttonSize,buttonPadding} = theme;
                changeTheme(readTheme({...theme,buttonPadding:{
                    ...buttonPadding,[buttonSize]:{...buttonPadding[buttonSize],[axis]:value},
                }}));
            },remember);
            syncFields.push(syncPadding);
            paintSizes = () => {
                const theme = getTheme();
                for (const [size,button] of buttons) {
                    button.style.cssText = themeVariables(theme,size);
                    button.setAttribute('aria-pressed',String(size === theme.buttonSize));
                }
            };
        }
        const row = document.createElement('div');
        row.className = 'inspectorSettings builderColors';
        for (const key of keys) {
            const size = themeSizes[key];
            const {label,input} = field(themeColors[key] ?? size[0],size ? 'number' : 'color');
            if (size) {
                Object.assign(input,{min:0,max:size[1],step:1});
                input.title = key.endsWith('Radius') ? 'Use 0 for square corners' : 'Use 0 to remove the border';
            }
            input.onfocus = remember;
            input.oninput = () => {
                if (!input.validity.valid || input.value === '') return;
                changeTheme({...getTheme(),[key]:size ? input.valueAsNumber : input.value});
            };
            row.append(label);
            syncFields.push(() => { input.value = getTheme()[key]; });
        }
        panel.append(row);
        if (title === 'Cards') {
            const keys = {block:'cardPaddingBlock',inline:'cardPaddingInline'};
            syncFields.push(paddingFields(panel,'Card',() => {
                const theme = getTheme();
                return {values:{block:theme.cardPaddingBlock,inline:theme.cardPaddingInline},defaults:null};
            },(axis,value) => changeTheme({...getTheme(),[keys[axis]]:value}),remember));
        }
    }
    const panel = group(parent,'Gradients');
    parent.prepend(panel);
    const scope = field('Apply to','text');
    const select = document.createElement('select');
    select.setAttribute('aria-label','Gradient scope');
    select.append(new Option('Site defaults','site'),new Option('Selected block','block'));
    scope.input.replaceWith(select);
    const defaults = document.createElement('div');
    const overrides = document.createElement('div');
    panel.append(scope.label,defaults,overrides);
    syncFields.push(gradients(defaults,themeGradients,key => getTheme()[key],(key,value) => {
        changeTheme({...getTheme(),[key]:value});
    },() => getTheme().accent,remember));
    let previousBlock;
    function syncGradientScope() {
        defaults.hidden = select.value !== 'site';
        overrides.hidden = !defaults.hidden;
        if (overrides.hidden) return;
        const block = selectedBlock();
        if (previousBlock === block && overrides.childElementCount) return;
        previousBlock = block;
        overrides.replaceChildren();
        const hint = document.createElement('p');
        hint.className = 'inspectorHint';
        hint.textContent = block ? 'Unchecked targets follow the site gradient.' : 'Select a content block to override its gradient.';
        overrides.append(hint);
        if (!block) return;
        const sync = gradients(overrides,blockGradients,key => block[key],(key,value) => {
            if (value) block[key] = value;
            else delete block[key];
            changed();
        },() => getTheme().accent,remember,key => {
            if (key === 'buttonGradient') return getTheme().buttonGradient;
            if (key === 'textGradient') return getTheme().textGradient;
            if (['columns','stats','pricing','product','mediaCard','imageGallery','videoGallery','bannerSlider','featureGrid','pricingGrid','testimonialGrid','brandStrip','portfolioGrid'].includes(block.type)) {
                return getTheme().cardGradient;
            }
            return ['hero','splitHero','header','footer','cta','contact','map','faq'].includes(block.type) ? getTheme().sectionGradient : null;
        });
        sync();
    }
    select.onchange = syncGradientScope;
    syncFields.push(syncGradientScope);
    function updateSkin() {
        const current = JSON.stringify(getTheme());
        for (const {button,theme} of options) button.setAttribute('aria-pressed',String(JSON.stringify(theme) === current));
        paintSizes();
    }
    function sync() {
        updateSkin();
        for (const update of syncFields) update();
    }
    return {sync, syncGradientScope};
}
