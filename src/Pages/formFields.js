export const formTypes = {
    text:'Text', email:'Email', tel:'Phone', url:'URL', number:'Number', date:'Date', time:'Time', 'datetime-local':'Date and time',
    textarea:'Long text', select:'Dropdown', radio:'Radio buttons', checkbox:'Checkbox',
};
export const formWidths = {auto:'Automatic',third:'One third',half:'Half',twoThirds:'Two thirds',full:'Full row'};
export const formLabelPositions = {above:'Above fields',beside:'Beside fields'};
export const fieldStyles = {outline:'Outline',filled:'Soft fill',line:'Underline'};
export const choiceStyles = {cards:'Cards',pills:'Pills',simple:'Simple'};
export const formFieldLabelPositions = {inherit:'Use form setting',...formLabelPositions};
export const fieldUsesPlaceholder = type => !['date','time','datetime-local','radio','checkbox'].includes(type);
const defaults = {type:'text',label:'Name',name:'name',placeholder:'',required:true,choices:''};
export const newFormField = () => ({...defaults,label:'New field',name:'field',required:false});
export const maxFormFields = 24;

export function readFormLayout(value, preset) {
    return {
        columns:[1,2,3].includes(value?.columns) ? value.columns
            : ['split','duo','reverse','editorial'].includes(preset) ? 2 : 1,
        labels:value?.labels === 'beside' ? 'beside' : 'above',
        fields:Object.hasOwn(fieldStyles,value?.fields) ? value.fields : 'outline',
        choices:Object.hasOwn(choiceStyles,value?.choices) ? value.choices : 'cards',
    };
}

export function defaultFormFields(type) {
    const email = {...defaults,type:'email',label:'Email',name:'email'};
    return type === 'newsletter' ? [email] : [{...defaults},email,{...defaults,type:'textarea',label:'Message',name:'message'}];
}

export function fieldBounds(field) {
    const number = field.type === 'number';
    const length = ['text','textarea','email','url','tel'].includes(field.type);
    const result = {};
    if (number) result.step = 'any';
    for (const key of ['min','max']) {
        const raw = String(field[key] ?? '').trim();
        if (number && raw && Number.isFinite(Number(raw))) result[key] = String(Number(raw));
        if (length && /^\d+$/.test(raw)) result[key + 'length'] = String(Math.min(8192,Number(raw)));
    }
    return result;
}

export function readFormFields(fields,type) {
    if (!Array.isArray(fields)) return defaultFormFields(type);
    return fields.filter(value => value && typeof value === 'object').slice(0,maxFormFields).map((value,index) => ({
        type:typeof value.type === 'string' && Object.hasOwn(formTypes,value.type) ? value.type : 'text',
        label:typeof value.label === 'string' ? value.label.slice(0,120) : 'Field ' + (index + 1),
        name:typeof value.name === 'string' ? value.name.slice(0,80) : 'field_' + (index + 1),
        placeholder:typeof value.placeholder === 'string' ? value.placeholder.slice(0,200) : '',
        required:value.required === true,
        min:typeof value.min === 'string' ? value.min.slice(0,24) : '',
        max:typeof value.max === 'string' ? value.max.slice(0,24) : '',
        when:typeof value.when === 'string' ? value.when.slice(0,80) : '',
        equals:typeof value.equals === 'string' ? value.equals.slice(0,2000) : '',
        choices:typeof value.choices === 'string' ? value.choices.slice(0,2000) : '',
        width:Object.hasOwn(formWidths,value.width) ? value.width : 'auto',
        labels:Object.hasOwn(formFieldLabelPositions,value.labels) ? value.labels : 'inherit',
        startRow:value.startRow === true,
    }));
}

export function renderFormFields(fields, layout, escape) {
    const {columns,labels} = layout;
    const groups = fields.map((field,index) => {
        let width = Object.hasOwn(formWidths,field.width) ? field.width : 'auto';
        if (width === 'auto' && ['textarea','radio'].includes(field.type)) width = 'full';
        const fieldLabels = Object.hasOwn(formLabelPositions,field.labels) ? field.labels : labels;
        const wrapper = '<div class="formFieldSlot formWidth-' + width
            + (field.startRow ? ' formNewRow' : '') + ' formLabels-' + fieldLabels + '"'
            + (field.when ? ' data-when="' + escape(field.when) + '" data-equals="' + escape(field.equals || '') + '"'
                + (field.required ? ' data-required' : '') : '') + '>';
        const label = escape(field.label.trim() || 'Field ' + (index + 1));
        const name = ' name="' + escape(field.name.trim() || 'field_' + (index + 1)) + '"';
        const required = (field.required && !field.when ? ' required' : '')
            + Object.entries(fieldBounds(field)).map(([key,value]) => ' ' + key + '="' + value + '"').join('');
        const placeholder = field.placeholder && fieldUsesPlaceholder(field.type) ? ' placeholder="' + escape(field.placeholder) + '"' : '';
        const options = field.choices.split(/\r?\n/).map(value => value.trim()).filter(Boolean).slice(0,40).map(escape);
        if (field.type === 'radio') {
            return wrapper + '<fieldset><legend>' + label + '</legend><div class="formOptions">' + options.map((option,i) =>
                '<label class="formChoice"><input type="radio"' + name + ' value="' + option + '"' + (i === 0 ? required : '') + '>' + option + '</label>').join('') + '</div></fieldset></div>';
        }
        if (field.type === 'checkbox') {
            return wrapper + '<label class="formChoice"><input type="checkbox"' + name + ' value="yes"' + required + '>' + label + '</label></div>';
        }
        let input;
        if (field.type === 'select') {
            input = '<span class="formSelect"><select' + name + required + '><option value="" selected' + (field.required && !field.when ? ' disabled' : '') + '>'
                + escape(field.placeholder || 'Choose an option') + '</option>'
                + options.map(option => '<option>' + option + '</option>').join('') + '</select></span>';
        } else if (field.type === 'textarea') {
            input = '<textarea' + name + placeholder + required + '></textarea>';
        } else {
            const autocomplete = ['email','tel','url'].includes(field.type) ? field.type : field.name === 'name' ? 'name' : '';
            input = '<input type="' + field.type + '"' + name + placeholder + required
                + (autocomplete ? ' autocomplete="' + autocomplete + '"' : '') + '>';
        }
        return wrapper + '<label class="formField"><span>' + label + '</span>' + input + '</label></div>';
    }).join('');
    return groups ? '<div class="formFieldsLayout fields-' + layout.fields + ' choices-' + layout.choices
        + '"><div class="formFieldsGrid formColumns-' + columns + '">' + groups + '</div></div>' : '';
}
