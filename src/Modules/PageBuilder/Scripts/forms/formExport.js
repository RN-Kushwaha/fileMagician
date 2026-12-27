import { readActions, readNewsletter, readThanks } from './formActions.js';
import { formTypes, maxFormFields } from './formFields.js';

// Inspect the final markup so shared layouts, overrides and custom HTML use the
// same field names and constraints as the visitor's actual form.
export function connectForms(doc,page,forms,site) {
    const logo = doc.querySelector('.siteBrand img[src],.siteFooter img[src]')?.getAttribute('src');
    let siteLogo = '';
    if (logo) {
        try {
            const url = new URL(logo,site?.publishing?.base || undefined);
            if (['http:','https:'].includes(url.protocol) && !url.username && !url.password) siteLogo = url.href;
        } catch {
            // A relative asset needs a public base URL before it can be used in email.
        }
    }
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
        const configured = attr('data-fm-actions');
        const actions = configured ? readActions(JSON.parse(configured)).filter(action => action.enabled) : [];
        for (const action of actions) {
            if (action.when && !fields[action.when]) fail('Choose an existing condition field.');
            if ((['reply','appointment'].includes(action.type) || action.type === 'notify' && action.field) && fields[action.field]?.type !== 'email') {
                fail('Choose an email field for the visitor address.');
            }
            if (action.type === 'notify' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(action.to)) fail('Enter a valid owner email address.');
            if (['tag','assign'].includes(action.type) && !action.value.trim()) fail('Enter a tag or department.');
        }
        const newsletter = kind === 'newsletter' ? readNewsletter(JSON.parse(attr('data-fm-newsletter') || 'null')) : null;
        if (newsletter) {
            newsletter.siteLogo = siteLogo;
            newsletter.siteName = site?.name || '';
            const consent = doc.createElement('label');
            const checkbox = doc.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.name = '_fm_consent';
            checkbox.value = '1';
            checkbox.required = true;
            consent.append(checkbox,doc.createTextNode(' ' + newsletter.consent));
            const submit = all('button[type=submit]')[0];
            if (submit) submit.before(consent);
            else Element.prototype.append.call(form,consent);
        }
        forms.set(id,{
            page, fields, kind, email, actions, newsletter, siteLogo, siteName:site?.name || '', thanks:readThanks(attr('data-fm-thanks')),
            connection:/^[a-z][a-z0-9-]{0,39}$/.test(attr('data-fm-connection') ?? '') ? attr('data-fm-connection') : '',
            title:all('h2,h3')[0]?.textContent.trim() || attr('aria-label') || 'Form',
            success:attr('data-success') || 'Thank you. Your submission has been received.',
        });
        Element.prototype.removeAttribute.call(form,'data-fm-actions');
        Element.prototype.removeAttribute.call(form,'data-fm-newsletter');
        Element.prototype.removeAttribute.call(form,'data-fm-thanks');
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
