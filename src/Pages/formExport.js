import storage from './FormStorage.php?raw';
import receiver from './submit.php.txt?raw';
import { formTypes, maxFormFields } from './formFields.js';

// Inspect the final markup so shared layouts, overrides and custom HTML use the
// same field names and constraints as the visitor's actual form.
export function connectForms(doc,page,forms) {
    const targets = doc.querySelectorAll('form[data-fm-inbox]');
    for (const [index,form] of targets.entries()) {
        const fields = Object.create(null);
        const fail = message => { throw new Error(page + ' · ' + message); };
        // Use the element prototype because a control named "querySelector" can shadow a form method.
        const all = selector => [...Element.prototype.querySelectorAll.call(form,selector)];
        const attr = key => Element.prototype.getAttribute.call(form,key);
        for (const input of all('input,select,textarea')) {
            const name = input.name;
            const type = input.localName === 'input' ? input.type : input.localName;
            const slot = input.closest('.formFieldSlot');
            const radio = type === 'radio' && slot ? [...slot.querySelectorAll('input[type=radio]')] : [];
            if (radio.length && radio[0] !== input && radio[0].name === name) continue;
            if (!/^[a-zA-Z][a-zA-Z0-9_-]{0,79}$/.test(name) || fields[name]) {
                fail('Use unique submission names starting with a letter, with letters, digits, underscores or dashes. Check “' + name + '”.');
            }
            if (!Object.hasOwn(formTypes,type) || input.multiple) fail('Unsupported field “' + name + '”.');
            const choices = type === 'select' ? [...input.options].map(o => o.value).filter(Boolean)
                : type === 'checkbox' ? [input.value] : radio.map(o => o.value);
            if (['select','radio'].includes(type) && !choices.length) fail('Add choices for “' + name + '”.');
            const min = input.getAttribute(type === 'number' ? 'min' : 'minlength') ?? '';
            const max = input.getAttribute(type === 'number' ? 'max' : 'maxlength') ?? '';
            if ([min,max].some(value => value && !Number.isFinite(Number(value))) || min && max && Number(min) > Number(max)) fail('Check the limits for “' + name + '”.');
            fields[name] = {
                type, choices, required:input.required || slot?.hasAttribute('data-required') === true, min, max,
                label:slot?.querySelector('legend,.formField>span,.formChoice')?.textContent.trim() || input.getAttribute('aria-label') || name,
                when:slot?.dataset.when ?? '', equals:slot?.dataset.equals ?? '',
            };
        }
        const kind = attr('data-fm-inbox');
        const email = kind === 'newsletter' ? Object.keys(fields).find(key =>
            fields[key].type === 'email' && fields[key].required && !fields[key].when) : null;
        if (kind === 'newsletter' && !email) fail('Newsletters need a required email field that is always visible.');
        const count = Object.keys(fields).length;
        if (!count || count > maxFormFields || all('.formFieldSlot').some(slot => !slot.querySelector('input,select,textarea'))) {
            fail('Check the number of fields and add options to every radio group.');
        }
        for (const [name,field] of Object.entries(fields)) {
            const parent = fields[field.when];
            if (field.when && (parent?.when !== '' || !parent.choices.includes(field.equals))) fail('Check the visibility rule for “' + name + '”.');
        }
        const id = page.slice(0,-5) + '-' + (index + 1);
        forms.set(id,{
            page, fields, kind, email,
            title:all('h2,h3')[0]?.textContent.trim() || attr('aria-label') || 'Form',
            success:attr('data-success') || 'Thank you. Your submission has been received.',
        });
        Element.prototype.setAttribute.call(form,'action','forms.php?form=' + id);
        Element.prototype.setAttribute.call(form,'method','post');
        const check = doc.createElement('input');
        check.name = '_fm_check';
        check.hidden = true;
        check.autocomplete = 'off';
        check.tabIndex = -1;
        Element.prototype.append.call(form,check);
    }
    return targets.length > 0;
}

export function formHandler(forms) {
    const bytes = new TextEncoder().encode(JSON.stringify(Object.fromEntries(forms)));
    let content = '';
    for (let i = 0; i < bytes.length; i += 8192) content += String.fromCharCode(...bytes.subarray(i,i + 8192));
    return storage + receiver.replace('__FORM_SCHEMA__', btoa(content));
}
