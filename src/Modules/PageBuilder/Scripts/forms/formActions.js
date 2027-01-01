const field = /^[a-zA-Z][a-zA-Z0-9_-]{0,79}$/;
const reference = /^[a-z][a-z0-9-]{0,39}$/;
const localPage = /^(?:[a-zA-Z0-9_-]+\/)*[a-zA-Z0-9_-]+\.html$/;
const text = (value,limit) => typeof value === 'string' ? value.slice(0,limit) : '';

export function readActions(value) {
    const ids = new Set();
    return (Array.isArray(value) ? value : []).slice(0,8).flatMap(action => {
        if (!action || !/^[a-f0-9-]{36}$/.test(action.id) || ids.has(action.id) ||
            !['notify','reply','tag','assign','receipt','appointment','webhook'].includes(action.type)) return [];
        ids.add(action.id);
        return [{
            id:action.id,type:action.type,enabled:action.enabled === true &&
                (!action.when || typeof action.when === 'string' && field.test(action.when)) &&
                (!action.connection || typeof action.connection === 'string' && reference.test(action.connection)),
            field:field.test(action.field ?? '') ? action.field : '',
            when:field.test(action.when ?? '') ? action.when : '',
            equals:text(action.equals,240),otherwise:action.otherwise === true,
            to:text(action.to,254),value:text(action.value,80),
            connection:reference.test(action.connection ?? '') ? action.connection : '',
            template:readTemplate(action.template),
        }];
    });
}

function readTemplate(input) {
    if (!input || typeof input !== 'object') return null;
    return {
        name:text(input.name,120),subject:text(input.subject,240),preheader:text(input.preheader,240),
        layout:text(input.layout,16),accent:text(input.accent,7),text:text(input.text,12000),
        blocks:(Array.isArray(input.blocks) ? input.blocks : []).slice(0,24).flatMap(block => block && typeof block === 'object' ? [{
            type:text(block.type,12),text:text(block.text,4800),second:text(block.second,2400),
            url:text(block.url,1200),when:text(block.when,80),equals:text(block.equals,240),
        }] : []),
    };
}

export function readThanks(value) {
    return typeof value === 'string' && value.length < 240 && localPage.test(value) ? value : '';
}

function templatePicker(parent,label,model,key,templateUrl,remember,changed,hint) {
    const wrapper = document.createElement('label');
    wrapper.className = 'inspectorField';
    const saved = document.createElement('select');
    saved.setAttribute('aria-label',label);
    const load = document.createElement('button');
    load.type = 'button';
    load.textContent = 'Load saved templates';
    const options = templates => {
        saved.replaceChildren(...(model[key] ? [new Option('Current · ' + model[key].name,'snapshot')] : []),
            new Option('Built-in template',''),...templates.map(template => new Option(template.name,template.id)));
    };
    options([]);
    const request = async id => {
        if (!templateUrl) throw new Error();
        const url = new URL(templateUrl,location.href);
        if (id) url.searchParams.set('template',id);
        const response = await fetch(url,{headers:{Accept:'application/json'}});
        if (!response.ok || response.redirected) throw new Error();
        return response.json();
    };
    load.onclick = async () => {
        load.disabled = true;
        try {
            const {templates} = await request();
            options(templates);
            hint.textContent = templates.length ? 'Choose a saved email template.' : 'This workspace has no saved email templates.';
        } catch {
            hint.textContent = 'Saved email templates could not be loaded.';
        } finally { load.disabled = false; }
    };
    saved.onchange = async () => {
        if (saved.value === 'snapshot') return;
        load.disabled = saved.disabled = true;
        try {
            const snapshot = saved.value ? readTemplate((await request(saved.value)).template) : null;
            if (!parent.isConnected) return;
            remember();
            model[key] = snapshot;
            changed();
            hint.textContent = snapshot ? 'Template copied into this action.' : 'Using the built-in template.';
        } catch {
            hint.textContent = 'Could not copy that template.';
        } finally {
            options([]);
            load.disabled = saved.disabled = false;
        }
    };
    wrapper.append(label,saved);
    parent.append(wrapper,load);
}

export function editFormActions(parent,delivery,remember,changed,mailUrl,templateUrl,suggestions) {
    const panel = document.createElement('details');
    const title = document.createElement('summary');
    title.textContent = 'Form actions';
    const list = document.createElement('ol');
    const hint = document.createElement('p');
    hint.className = 'inspectorHint';
    hint.setAttribute('role','status');
    const add = button('Add action',() => {
        if (delivery.actions.length >= 8) return;
        remember();
        delivery.actions.push({id:crypto.randomUUID(),type:'notify',enabled:false,template:null});
        changed();
        draw();
    });
    const test = document.createElement('details');
    const testSummary = document.createElement('summary');
    testSummary.textContent = 'Test rules with sample answers';
    const sample = document.createElement('textarea');
    sample.value = '{}';
    sample.setAttribute('aria-label','Sample answers as JSON');
    const outcomes = document.createElement('output');
    test.append(testSummary,sample,button('Check rules',() => {
        try {
            const values = JSON.parse(sample.value);
            if (!values || Array.isArray(values) || typeof values !== 'object') throw new Error();
            if (Object.values(values).some(value => typeof value !== 'string')) throw new Error();
            const matches = readActions(delivery.actions).filter(action => {
                const value = Object.hasOwn(values,action.when) ? values[action.when].trim() : '';
                return action.enabled && (!action.when || (value === action.equals) !== action.otherwise);
            });
            outcomes.textContent = matches.length ? matches.map(action => labels[action.type] + (action.value ? ' · ' + action.value : '')).join(', ')
                : 'No enabled actions match.';
        } catch {
            outcomes.textContent = 'Enter a JSON object with field names and string values.';
        }
    }),outcomes);
    panel.append(title,list,add,hint,test);

    const labels = {notify:'Notify owner',reply:'Reply to visitor',tag:'Tag submission',assign:'Assign department',receipt:'Offer a downloadable receipt',
        appointment:'Acknowledge an appointment request',webhook:'Post submission to the site webhook'};
    function button(label,click) {
        const control = document.createElement('button');
        control.type = 'button';
        control.textContent = label;
        control.onclick = click;
        return control;
    }
    function fieldLabel(node,label,control) {
        const wrapper = document.createElement('label');
        wrapper.className = 'inspectorField';
        const span = document.createElement('span');
        span.textContent = label;
        wrapper.append(span,control);
        node.append(wrapper);
    }
    function move(index,offset) {
        const next = index + offset;
        if (next < 0 || next >= delivery.actions.length) return;
        remember();
        const [action] = delivery.actions.splice(index,1);
        delivery.actions.splice(next,0,action);
        changed();
        draw();
    }
    function draw() {
        list.replaceChildren();
        add.disabled = delivery.actions.length >= 8;
        delivery.actions.forEach((action,index) => {
            const item = document.createElement('li');
            const editor = document.createElement('details');
            editor.open = true;
            const summary = document.createElement('summary');
            summary.textContent = labels[action.type];
            editor.append(summary);
            const kind = document.createElement('select');
            kind.replaceChildren(...Object.entries(labels).map(([id,label]) => new Option(label,id)));
            kind.value = action.type;
            kind.onchange = () => { remember(); action.type = kind.value; changed(); draw(); };
            fieldLabel(editor,'Action',kind);
            const check = (key,label) => {
                const control = document.createElement('input');
                control.type = 'checkbox';
                control.checked = !!action[key];
                control.onchange = () => { remember(); action[key] = control.checked; changed(); };
                fieldLabel(editor,label,control);
            };
            const input = (key,label,limit,type = 'text') => {
                const control = document.createElement('input');
                control.type = type;
                if (suggestions[key]) control.setAttribute('list',suggestions[key]);
                control.maxLength = limit;
                control.value = action[key] ?? '';
                control.onfocus = remember;
                control.oninput = () => { action[key] = control.value; changed(); };
                fieldLabel(editor,label,control);
            };
            check('enabled','Enable action');
            if (action.type === 'notify') {
                input('to','Owner email',254,'email');
                input('field','Visitor email field for Reply-To (optional)',80);
            }
            if (['reply','appointment'].includes(action.type)) input('field','Visitor email field',80);
            if (['notify','reply','appointment'].includes(action.type)) {
                input('connection','Connection override',40);
                templatePicker(editor,'Email template',action,'template',templateUrl,remember,changed,hint);
                const design = document.createElement('a');
                design.href = mailUrl('templates');
                design.target = '_blank';
                design.rel = 'noopener';
                design.textContent = 'Open Email Template Designer';
                editor.append(design);
            } else if (['tag','assign'].includes(action.type)) input('value',action.type === 'tag' ? 'Tag' : 'Department',80);
            input('when','Condition field (optional)',80);
            input('equals','Field equals',240);
            check('otherwise','Otherwise');
            editor.append(button('Move up',() => move(index,-1)),button('Move down',() => move(index,1)),button('Remove action',() => {
                remember();
                delivery.actions.splice(index,1);
                changed();
                draw();
            }));
            item.append(editor);
            list.append(item);
        });
    }
    draw();
    parent.append(panel);
    return panel;
}

export function readNewsletter(value) {
    return /^[a-z][a-z0-9-]{0,39}$/.test(value?.list ?? '') ? {
        list:value.list,confirmedPage:readThanks(value.confirmedPage),unsubscribedPage:readThanks(value.unsubscribedPage),
        verification:readTemplate(value.verification),welcome:readTemplate(value.welcome),
        optIn:value.optIn === 'single' ? 'single' : 'double',
        consent:text(value.consent,240) || 'I agree to receive this newsletter.',
        expiry:Math.max(1,Math.min(168,Math.round(Number(value.expiry)) || 48)),
        connection:reference.test(value.connection ?? '') ? value.connection : '',
    } : null;
}

export function editNewsletter(parent,delivery,remember,changed,templateUrl,suggestions) {
    const section = document.createElement('details');
    const title = document.createElement('summary');
    title.textContent = 'Newsletter consent';
    section.append(title);
    const current = delivery.newsletter ?? {list:'',optIn:'double',consent:'I agree to receive this newsletter.',expiry:48,connection:''};
    const inputs = {
        list:document.createElement('input'),
        optIn:document.createElement('select'),
        consent:document.createElement('input'),
        expiry:document.createElement('input'),
        connection:document.createElement('input'),
        confirmedPage:document.createElement('input'),
        unsubscribedPage:document.createElement('input'),
    };
    for (const input of [inputs.confirmedPage,inputs.unsubscribedPage]) {
        input.placeholder = 'Optional local page, e.g. thanks.html';
        input.maxLength = 239;
    }
    inputs.list.maxLength = 40;
    inputs.list.placeholder = 'Leave empty to collect signups only';
    inputs.optIn.append(new Option('Double opt-in','double'),new Option('Single opt-in','single'));
    inputs.consent.maxLength = 240;
    inputs.connection.maxLength = 40;
    inputs.connection.setAttribute('list',suggestions.connection);
    inputs.expiry.type = 'number';
    inputs.expiry.min = '1';
    inputs.expiry.max = '168';
    for (const [key,label] of [
        ['list','Subscriber list reference'],['optIn','Opt-in'],['consent','Consent wording'],
        ['expiry','Verification link lifetime (hours)'],['connection','Newsletter connection'],
        ['confirmedPage','After confirmation'],['unsubscribedPage','After unsubscribe'],
    ]) {
        const wrapper = document.createElement('label');
        wrapper.className = 'inspectorField';
        const span = document.createElement('span');
        span.textContent = label;
        const control = inputs[key];
        control.value = current[key] ?? '';
        control.onfocus = remember;
        control.oninput = () => {
            current[key] = control.value;
            delivery.newsletter = readNewsletter(current);
            changed();
        };
        wrapper.append(span,control);
        section.append(wrapper);
    }
    const hint = document.createElement('p');
    hint.className = 'inspectorHint';
    hint.setAttribute('role','status');
    hint.textContent = 'Use {{verification_url}} or {{unsubscribe_url}} as the button destination. A missing link is added automatically.';
    for (const [key,label] of [['verification','Verification template'],['welcome','Welcome template']]) {
        templatePicker(section,label,current,key,templateUrl,remember,() => {
            delivery.newsletter = readNewsletter(current);
            changed();
        },hint);
    }
    section.append(hint);
    parent.append(section);
    return section;
}
