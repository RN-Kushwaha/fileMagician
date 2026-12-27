import { deliveryControls } from '../forms/formDelivery.js';
import { brandIcon, paymentIcons, socialIcons } from '../components/brandIcons.js';
import { newsletterPositions, profileUrl, readFooterOptions, signupUrl, socialStyles } from './footerOptions.js';

export function editFooterOptions(parent,block,remember,changed,mailUrl,templateUrl) {
    const settings = readFooterOptions(block.footerOptions);
    function save() {
        block.footerOptions = settings;
        changed();
    }
    function panel(title) {
        const section = document.createElement('details');
        section.className = 'builderSettingsGroup footerSettings';
        const summary = document.createElement('summary');
        summary.textContent = title;
        section.append(summary);
        parent.append(section);
        return section;
    }
    function control(parent,label,input) {
        const wrapper = document.createElement('label');
        wrapper.className = 'inspectorField';
        const caption = document.createElement('span');
        caption.textContent = label;
        input.setAttribute('aria-label',label);
        wrapper.append(caption,input);
        parent.append(wrapper);
        return wrapper;
    }
    function select(parent,key,label,choices,update) {
        const input = document.createElement('select');
        input.append(...Object.entries(choices).map(([value,name]) => new Option(name,value)));
        input.value = settings[key];
        control(parent,label,input);
        input.onchange = () => {
            remember();
            settings[key] = key === 'columns' ? Number(input.value) : input.value;
            update?.();
            save();
        };
    }
    function input(parent,model,key,label,max,validate) {
        const field = document.createElement('input');
        field.value = model[key] ?? '';
        field.maxLength = max;
        field.onfocus = remember;
        field.oninput = () => {
            model[key] = field.value;
            validate?.(field);
            save();
        };
        const wrapper = control(parent,label,field);
        validate?.(field);
        return wrapper;
    }

    const layout = panel('Columns & back to top');
    const widths = document.createElement('div');
    widths.className = 'footerWidths';
    function renderWidths() {
        widths.replaceChildren();
        for (let index = 0; index < settings.columns; index++) {
            const weight = document.createElement('select');
            for (let i = 1; i <= 9; i++) weight.add(new Option(i + '×',i));
            weight.value = settings.widths[index];
            control(widths,'Column ' + (index + 1) + ' width',weight);
            weight.onchange = () => {
                remember();
                settings.widths[index] = Number(weight.value);
                save();
            };
        }
    }
    select(layout,'columns','Desktop columns',{0:'Automatic',1:'1',2:'2',3:'3',4:'4',5:'5',6:'6'},renderWidths);
    const hint = document.createElement('p');
    hint.className = 'inspectorHint';
    hint.textContent = 'The brand comes first, followed by link groups and an optional signup. A 2× column takes twice the space of a 1× column.';
    layout.append(widths,hint);
    renderWidths();
    const top = document.createElement('label');
    top.className = 'inspectorCheck';
    const check = document.createElement('input');
    check.type = 'checkbox';
    check.checked = settings.backToTop;
    check.onchange = () => {
        remember();
        settings.backToTop = check.checked;
        save();
    };
    top.append(check,'Back to top button');
    layout.append(top);

    const social = panel('Social media icons');
    select(social,'socialStyle','Icon style',socialStyles);
    for (const name of Object.keys(socialIcons)) {
        const wrapper = input(social,settings.socials,name,name + ' URL',2000,field => {
            field.placeholder = name + ' URL';
            field.setAttribute('aria-invalid',!!field.value && !profileUrl(field.value));
        });
        wrapper.classList.add('footerProfile');
        wrapper.firstChild.innerHTML = brandIcon(name);
        wrapper.title = name + ' URL';
    }

    const signup = panel('Newsletter signup');
    const fields = document.createElement('div');
    const update = () => { fields.hidden = settings.newsletter === 'off'; };
    select(signup,'newsletter','Signup placement',newsletterPositions,update);
    signup.append(fields);
    update();
    input(fields,settings,'signupTitle','Signup heading',120);
    input(fields,settings,'signupText','Signup description',400);
    input(fields,settings,'signupButton','Subscribe button label',60);
    input(fields,settings,'signupName','Email field name',80);
    const external = input(fields,settings,'signupAction','Newsletter submission URL',2000,field => {
        field.placeholder = 'https:// or /subscribe';
        const valid = signupUrl(field.value);
        field.setAttribute('aria-invalid',!!field.value && !valid);
    });
    deliveryControls(fields,settings,external,remember,save,mailUrl,templateUrl,'newsletter');

    const payments = panel('Payment icons');
    const list = document.createElement('div');
    list.className = 'footerPaymentChoices';
    for (const name of Object.keys(paymentIcons)) {
        const button = document.createElement('button');
        button.type = 'button';
        button.title = name;
        button.setAttribute('aria-label',name);
        button.setAttribute('aria-pressed',settings.payments.includes(name));
        button.innerHTML = brandIcon(name);
        button.onclick = () => {
            remember();
            const active = settings.payments.includes(name);
            settings.payments = Object.keys(paymentIcons).filter(item => item === name ? !active : settings.payments.includes(item));
            button.setAttribute('aria-pressed',!active);
            save();
        };
        list.append(button);
    }
    payments.append(list);
}
