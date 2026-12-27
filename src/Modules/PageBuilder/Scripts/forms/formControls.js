import { ArrowDown, ArrowUp, createElement, GripVertical, Plus, Trash2 } from 'lucide';
import { confirmRemoval } from '../../../../Shared/Scripts/panels.js';
import { choiceStyles, fieldStyles, fieldUsesPlaceholder, formFieldLabelPositions, formLabelPositions, formTypes, formWidths, maxFormFields,
    newFormField, readFormLayout } from './formFields.js';

export function addFormControls(container,block,remember,changed,beginDrag,endDrag) {
    const panel = document.createElement('section');
    const layoutHeading = document.createElement('h3');
    layoutHeading.textContent = 'Form layout';
    const layoutControls = document.createElement('div');
    layoutControls.className = 'inspectorSettings builderColors';
    const layout = readFormLayout(block.formLayout,block.layout);
    for (const [key,label,choices] of [
        ['columns','Form columns',{1:'1 column',2:'2 columns',3:'3 columns'}],
        ['labels','Form labels',formLabelPositions],
        ['fields','Field style',fieldStyles],
        ['choices','Choice style',choiceStyles],
    ]) {
        const wrapper = document.createElement('label');
        wrapper.className = 'inspectorField';
        const caption = document.createElement('span');
        caption.textContent = label;
        const input = document.createElement('select');
        input.setAttribute('aria-label',label);
        input.append(...Object.entries(choices).map(([value,text]) => new Option(text,value)));
        input.value = layout[key];
        input.onchange = () => {
            remember();
            layout[key] = key === 'columns' ? Number(input.value) : input.value;
            block.formLayout = {...layout};
            changed();
        };
        wrapper.append(caption,input);
        layoutControls.append(wrapper);
    }
    const heading = document.createElement('h3');
    heading.textContent = 'Form fields';
    const list = document.createElement('div');
    const palette = document.createElement('div');
    palette.className = 'formFieldPalette';
    const help = document.createElement('p');
    help.className = 'inspectorHint';
    help.textContent = 'Click to add or drag into the form or field list. Drag a field heading to reorder.';
    panel.append(layoutHeading,layoutControls,heading,help,palette,list);
    container.append(panel);

    function button(label, icon, handler) {
        const control = document.createElement('button');
        control.type = 'button';
        control.className = 'iconButton';
        control.title = label;
        control.setAttribute('aria-label',label);
        control.append(createElement(icon,{'aria-hidden':'true'}));
        control.onclick = handler;
        return control;
    }

    const fields = block.formFields;
    function insert(type,index = fields.length,from = -1) {
        if (from === -1 && fields.length >= maxFormFields) return;
        remember();
        let field;
        if (from >= 0) {
            [field] = fields.splice(from,1);
            if (from < index) index--;
        } else {
            field = newFormField();
            if (type) {
                field.type = type;
                field.label = formTypes[type];
                if (['radio','select'].includes(type)) field.choices = 'Option 1\nOption 2';
            }
            const base = type || 'field';
            let suffix = type ? 2 : fields.length + 1;
            field.name = type || base + '_' + suffix++;
            while (fields.some(item => item.name === field.name)) field.name = base + '_' + suffix++;
        }
        fields.splice(index,0,field);
        render(index);
        changed();
        list.children[index].querySelector(from >= 0 ? 'summary' : 'input').focus();
    }
    let drop;
    function draggable(node,type,from = -1) {
        node.draggable = true;
        node.ondragstart = event => {
            drop = index => insert(type,index,from);
            beginDrag(event,{fieldDrop:drop,moving:from >= 0});
        };
        node.ondragend = clear;
    }
    function clear() {
        drop = null;
        list.querySelector('[data-edge]')?.removeAttribute('data-edge');
        endDrag();
    }
    for (const [type,label] of Object.entries(formTypes)) {
        const add = document.createElement('button');
        add.type = 'button';
        add.textContent = label;
        add.title = 'Add ' + label;
        add.dataset.fieldType = type;
        add.onclick = () => insert(type);
        draggable(add,type);
        palette.append(add);
    }
    list.ondragover = event => {
        if (!drop) return;
        event.preventDefault();
        list.querySelector('[data-edge]')?.removeAttribute('data-edge');
        const row = event.target.closest('details') ?? list.lastElementChild;
        const rect = row.getBoundingClientRect();
        row.dataset.edge = row === list.lastElementChild || event.clientY < rect.top + rect.height / 2 ? 'before' : 'after';
    };
    list.ondrop = event => {
        if (!drop) return;
        event.preventDefault();
        const row = list.querySelector('[data-edge]');
        const index = row ? [...list.children].indexOf(row) + Number(row.dataset.edge === 'after') : fields.length;
        const apply = drop;
        clear();
        apply(index);
    };
    function ruleControl(group,field,index) {
        const options = fields.filter(item => item !== field && !item.when && item.name.trim() && ['checkbox','radio','select'].includes(item.type));
        if ((!options.length && !field.when) || fields.some(item => item.when && item.when === field.name)) return;
        const label = document.createElement('label');
        label.className = 'inspectorField';
        label.textContent = 'Show field when';
        const select = document.createElement('select');
        select.append(new Option('Always',''));
        for (const item of options) {
            const values = item.type === 'checkbox' ? ['yes'] : item.choices.split(/\r?\n/).map(v => v.trim()).filter(Boolean).slice(0,40);
            for (const value of values) {
                const name = item.name.trim();
                const option = new Option(item.label + ' = ' + value,JSON.stringify([name,value]));
                option.selected = field.when === name && field.equals === value;
                select.append(option);
            }
        }
        if (field.when && !select.value) {
            const missing = new Option('Missing choice — update rule','missing',false,true);
            missing.disabled = true;
            select.append(missing);
        }
        select.onchange = () => {
            remember();
            [field.when,field.equals] = select.value ? JSON.parse(select.value) : ['',''];
            render(index);
            changed();
        };
        label.append(select);
        group.append(label);
    }

    function render(active = 0) {
        list.replaceChildren();
        for (const button of palette.children) button.disabled = fields.length >= maxFormFields;
        for (const [index,field] of fields.entries()) {
            const group = document.createElement('details');
            group.className = 'builderSettingsGroup';
            group.name = 'builder-form-field';
            group.open = index === active;
            const summary = document.createElement('summary');
            const nameLabel = document.createElement('span');
            nameLabel.textContent = field.label || 'Field ' + (index + 1);
            summary.append(createElement(GripVertical,{'aria-hidden':'true'}),nameLabel);
            draggable(summary,field.type,index);
            group.append(summary);
            for (const [key,name,kind,options] of [
                ['type','Field type','select',formTypes], ['label','Label','input',120], ['name','Submission name','input',80],
                ['placeholder','Placeholder','input',200], ['choices','Options, one per line','textarea',2000],
                ['min',field.type === 'number' ? 'Minimum value' : 'Minimum length','input',24],
                ['max',field.type === 'number' ? 'Maximum value' : 'Maximum length','input',24],
                ['required','Required','checkbox'], ['width','Field width','select',formWidths],
                ['labels','Field label position','select',formFieldLabelPositions], ['startRow','Start on a new row','checkbox'],
            ]) {
                const bound = key === 'min' || key === 'max';
                if (bound && !['text','textarea','tel','url','email','number'].includes(field.type)) continue;
                if (key === 'choices' && !['radio','select'].includes(field.type)) continue;
                if (key === 'placeholder' && !fieldUsesPlaceholder(field.type)) continue;
                if (key === 'labels' && ['radio','checkbox'].includes(field.type)) continue;
                const wrapper = document.createElement('label');
                const caption = document.createElement('span');
                const check = kind === 'checkbox';
                const input = document.createElement(check ? 'input' : kind);
                caption.textContent = name;
                wrapper.className = check ? 'inspectorCheck' : 'inspectorField';
                if (check) {
                    input.type = 'checkbox';
                    input.checked = field[key] === true;
                    wrapper.append(input,caption);
                } else {
                    if (kind === 'select') {
                        input.setAttribute('aria-label',name);
                        input.append(...Object.entries(options).map(([value,text]) => new Option(text,value)));
                    } else input.maxLength = options;
                    if (bound) {
                        input.type = 'number';
                        if (field.type === 'number') input.step = 'any';
                        else { input.min = '0'; input.max = '8192'; }
                    }
                    input.value = field[key] ?? (key === 'width' ? 'auto' : key === 'labels' ? 'inherit' : '');
                    wrapper.append(caption,input);
                }
                if (check || kind === 'select') {
                    input.onchange = () => {
                        remember();
                        field[key] = check ? input.checked : input.value;
                        if (key === 'type') {
                            field.min = field.max = '';
                            render(index);
                            list.children[index].querySelector('select').focus();
                        }
                        changed();
                    };
                } else {
                    let previousName = field.name.trim();
                    input.onfocus = remember;
                    input.oninput = () => {
                        if (key === 'name' && input.value.trim()) {
                            for (const item of fields) if (item.when && item.when === previousName) item.when = input.value.trim();
                            previousName = input.value.trim();
                        }
                        field[key] = input.value;
                        if (key === 'label') nameLabel.textContent = field.label || 'Field ' + (index + 1);
                        changed();
                    };
                }
                group.append(wrapper);
            }
            group.ontoggle = () => {
                if (!group.open || !group.isConnected) return;
                group.querySelector('[data-rule]')?.remove();
                const rule = document.createElement('div');
                rule.dataset.rule = '';
                ruleControl(rule,field,index);
                group.insertBefore(rule,commands);
            };
            const commands = document.createElement('div');
            commands.className = 'compactToolbar toolbarControls builderPageCommands';
            for (const [direction,name,icon] of [[-1,'Move up',ArrowUp],[1,'Move down',ArrowDown]]) {
                const control = button(name,icon,() => {
                    remember();
                    [fields[index],fields[index + direction]] = [fields[index + direction],fields[index]];
                    render(index + direction);
                    changed();
                    list.children[index + direction].querySelector('summary').focus();
                });
                control.disabled = !fields[index + direction];
                commands.append(control);
            }
            const remove = button('Remove field',Trash2,async () => {
                const dependent = fields.filter(item => item.when && item.when === field.name.trim());
                if (!await confirmRemoval(dependent.length ? 'Delete field and clear dependent rules' : 'Delete field', remove)
                    || !list.isConnected || !fields.includes(field)) return;
                remember();
                for (const item of dependent) item.when = item.equals = '';
                fields.splice(fields.indexOf(field),1);
                render(Math.min(index,fields.length - 1));
                changed();
                (list.querySelector('details[open] summary') ?? list.lastElementChild)?.focus();
            });
            remove.classList.add('danger');
            commands.append(remove);
            group.append(commands);
            list.append(group);
        }
        const add = button('Add field',Plus,() => insert());
        add.disabled = fields.length >= maxFormFields;
        list.append(add);
    }
    render();
}
